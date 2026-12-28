<?php

namespace App\Http\Controllers\Cms;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\CmsDraftFlag;
use App\Support\CmsRecordVersion;
use App\Support\PhoneNumber;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\NotificationController;
use App\Jobs\FulfillSupplierOrderJob;
use App\Models\User;
use App\Order;
use App\CreditLedgerEntry;
use App\Services\Credits\CreditLedger;
use App\Services\Credits\DuplicateLedgerEntryException;
use App\Services\Credits\InsufficientCreditsException;
use App\Services\Credits\StatusChangeRefusedException;
use App\Services\Credits\StatusChangeOutcome;
use App\Services\Credits\SupplierFailedOrderException;
use App\Services\Orders\OrderOutcomeNotifier;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;

class OrdersController extends Controller
{
    /** @var CmsPageController */
    protected $cmsPageController;

    public function __construct(CmsPageController $cmsPageController)
    {
        $this->cmsPageController = $cmsPageController;
    }

    /**
     * Total profit across approved orders, or NULL when it cannot be computed.
     *
     * Returning null rather than 0.0 on failure is the point. This used to be
     * `catch (\Throwable) { return 0.0; }` with no logging, so any breakage showed
     * the admin a confident "$0.00" indistinguishable from a genuinely zero-profit
     * day. The view renders "unavailable" for null.
     */
    public static function calculateTotalProfit(): ?float
    {
        try {
            // Without the list's search scope: it narrowed this total to the searched rows for
            // a role admin, so a search for one order showed that order's profit.
            $profit = Order::withoutGlobalScope(\App\Http\Middleware\SanitizeCmsListFilters::SEARCH_SCOPE)
                ->where('statuses_id', Order::STATUS_APPROVED)
                // INNER JOIN: orders whose variation was deleted drop out entirely.
                // orders.product_variation_id still has no foreign key.
                ->join('products_variations', 'orders.product_variation_id', '=', 'products_variations.id')
                ->selectRaw('COALESCE(SUM(orders.total_price - (CASE WHEN products_variations.external_type = \'sms-credit-custom\' THEN COALESCE(orders.cost_total,0) ELSE COALESCE(products_variations.cost_price,0) * COALESCE(orders.quantity,1) END)),0) as total_profit')
                ->value('total_profit');

            return (float) $profit;
        } catch (\Throwable $e) {
            Log::error('Total profit calculation failed', ['exception' => $e]);

            return null;
        }
    }

    /**
     * The recipient number is a plain text field here. Changing it is how staff correct a
     * customer's typo, but it must still be a Lebanese mobile (stored in the one shape the
     * connectors read), and never after a supplier has the order: the supplier would hold
     * the old number while the order claimed the new one.
     */
    private function guardRecipientPhone(Request $request, int $id): void
    {
        if (!$request->has('recipient_phone_number')) {
            return;
        }

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);
        $new = trim((string) $request->input('recipient_phone_number'));
        $current = trim((string) ($order->recipient_phone_number ?? ''));

        if (!$order || $new === $current) {
            return;
        }

        if (filled($order->external_order_id)) {
            throw ValidationException::withMessages([
                'recipient_phone_number' => ['A supplier already has this order; its number can no longer be changed here.'],
            ]);
        }

        if ($new === '') {
            return;
        }

        if (!PhoneNumber::isLebaneseMobile($new)) {
            throw ValidationException::withMessages([
                'recipient_phone_number' => ['Enter a Lebanese mobile number, for example 03 123 456 or 71 123 456.'],
            ]);
        }

        $request->merge(['recipient_phone_number' => PhoneNumber::toLebaneseNational($new)]);
    }

    /**
     * The same lock for the account or player ID: once a supplier has the order it was sent
     * for the stored ID, and changing ours would only make the record name an account that
     * was never topped up.
     */
    private function guardRecipientUser(Request $request, int $id): void
    {
        if (!$request->has('recipient_user')) {
            return;
        }

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);

        if (!$order || blank($order->external_order_id)) {
            return;
        }

        if (trim((string) $request->input('recipient_user')) !== trim((string) ($order->recipient_user ?? ''))) {
            throw ValidationException::withMessages([
                'recipient_user' => ['A supplier already has this order; its recipient can no longer be changed here.'],
            ]);
        }
    }

    public function update(Request $request, $id)
    {
        // Validated before the vendor write so an out-of-range status is rejected
        // rather than persisted. The money decision below does NOT read this value —
        // it re-reads the row under a lock — but a bad value should still 422 early.
        $request->validate([
            'statuses_id' => ['required', Rule::in([
                Order::STATUS_APPROVED,
                Order::STATUS_REJECTED,
                Order::STATUS_PENDING,
            ])],
        ]);

        // The vendor's draft flag skips its validation and nulls any field left out.
        CmsDraftFlag::strip($request);

        $this->guardRecipientPhone($request, (int) $id);
        $this->guardRecipientUser($request, (int) $id);

        // The row is held through the vendor save. The vendor writes back every field the
        // form loaded, so a form opened before a colleague's decision or the supplier's
        // delivery would put the old status and an empty code back.
        $before = null;

        $redirect = DB::transaction(function () use ($request, $id, &$before) {
            $current = Order::withoutGlobalScope('cms_draft_flag')->whereKey($id)->lockForUpdate()->first();
            $before = $current ? (int) $current->statuses_id : null;

            if ($current && CmsRecordVersion::isStale($request->input(CmsRecordVersion::FIELD), $current)) {
                throw ValidationException::withMessages([CmsRecordVersion::FIELD => [CmsRecordVersion::MESSAGE]]);
            }

            return $this->cmsPageController->update($request, $id, 'orders', 'App\Order', self::class);
        });

        try {
            $outcome = $this->applyStatusChange((int) $id);
        } catch (InsufficientCreditsException|SupplierFailedOrderException|StatusChangeRefusedException $e) {
            $this->undoRefusedStatus((int) $id, $e->revertTo);

            // 422 renders as a bullet list in the CMS toast (see main.js:414).
            throw ValidationException::withMessages(['statuses_id' => [$e->getMessage()]]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Anything else. The status was already saved, so left alone the order would
            // read Rejected with nothing refunded (or Approved with nothing charged).
            Log::error('Order status change failed; status put back', ['order_id' => (int) $id, 'exception' => $e]);
            $this->undoRefusedStatus((int) $id, $before ?? Order::STATUS_PENDING);

            throw ValidationException::withMessages(['statuses_id' => [self::UNEXPECTED]]);
        }

        // Side effects run OUTSIDE the transaction, driven by what actually happened
        // rather than by $request->statuses_id. Previously a failing mail server or a
        // slow supplier call sat inside the same request as the money movement.
        if ($outcome && $outcome->shouldFulfill) {
            $this->dispatchFulfillment((int) $id);
        }

        if ($outcome) {
            $this->notify($outcome, (int) $id);
        }

        return $redirect;
    }

    /**
     * Apply one status to many orders at once.
     *
     * The CMS shipped with exactly one bulk action (delete), so working a day's
     * orders meant opening each record, changing a dropdown, saving, and navigating
     * back. This is the same operation applied to a selection.
     *
     * CRITICAL: it routes through the very same applyStatusChange() the single-record
     * path uses. That is what guarantees a bulk approve cannot bypass refunds,
     * re-debits, the balance check or supplier fulfillment — there is no second
     * implementation of the money rules to drift out of sync.
     *
     * One transaction per order, not one for the batch: a single user who cannot
     * cover a re-debit should fail on their own row while the rest succeed.
     */
    public function bulkStatus(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'string', 'max:10000'],
            'statuses_id' => ['required', Rule::in([
                Order::STATUS_APPROVED,
                Order::STATUS_REJECTED,
                Order::STATUS_PENDING,
            ])],
            // Missing means true: only a form that rendered the toggle sends it, and it
            // posts a hidden 0 first so an unchecked box really arrives as 0.
            'notify_customer' => ['sometimes', 'boolean'],
            'rejected_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $notifyCustomer = (bool) ($data['notify_customer'] ?? true);
        $reason = trim((string) ($data['rejected_reason'] ?? '')) ?: null;

        $ids = collect(explode(',', $data['ids']))
            ->map(fn ($id) => (int) trim($id))
            ->filter()
            ->unique()
            ->take(500) // bound the work a single request can do
            ->values();

        $status = (int) $data['statuses_id'];
        $applied = 0;
        $unchanged = 0;
        $failures = [];
        $toFulfill = [];
        $toNotify = [];

        foreach ($ids as $id) {
            $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);

            if (!$order) {
                continue;
            }

            $previous = (int) $order->statuses_id;

            if ($previous === $status) {
                $unchanged++;
                continue;
            }

            $order->statuses_id = $status;
            $order->saveQuietly();

            try {
                $outcome = $this->applyStatusChange($id);

                if ($outcome && $outcome->shouldFulfill) {
                    $toFulfill[] = $id;
                }

                if ($outcome) {
                    // Written even when empty, so an old reason is not shown for this decision.
                    if ($outcome->to === Order::STATUS_REJECTED) {
                        Order::withoutGlobalScope('cms_draft_flag')->where('id', $id)->update(['rejected_reason' => $reason]);
                    }

                    $toNotify[] = [$outcome, $id];
                }

                $applied++;
            } catch (InsufficientCreditsException|SupplierFailedOrderException|StatusChangeRefusedException $e) {
                // Put this one back and keep going.
                $this->undoRefusedStatus((int) $id, $e->revertTo);

                $failures[] = "#{$id}: " . $e->getMessage();
            } catch (\Throwable $e) {
                // One order that cannot be settled must not stop the run half way.
                Log::error('Order status change failed; status put back', ['order_id' => (int) $id, 'exception' => $e]);
                $this->undoRefusedStatus((int) $id, $previous);

                $failures[] = "#{$id}: " . self::UNEXPECTED;
            }
        }

        // Dispatched after every transaction has committed.
        foreach ($toFulfill as $id) {
            $this->dispatchFulfillment($id);
        }

        // Same rule for the customer-facing side effects: a bulk approve of N orders
        // owes N customers a message, and it goes out through the same notify() the
        // single-record path uses so the two cannot say different things.
        foreach ($toNotify as [$outcome, $id]) {
            $this->notify($outcome, $id, $notifyCustomer);
        }

        return back()->with('success', $this->bulkSummary($applied, $unchanged, $failures));
    }

    /**
     * Take back a status write the money rules refused.
     *
     * The status goes back to what the ledger reflects NOW, in one statement. Writing the value
     * read before the refusal put "Rejected" over a colleague's approval that had settled in
     * between, leaving an order shown as rejected while the customer stayed charged.
     */
    private const UNEXPECTED = 'The status could not be changed because of an unexpected error. Nothing was charged or refunded. Try again, and report it if it happens again.';

    private function undoRefusedStatus(int $id, int $fallback): void
    {
        Order::withoutGlobalScope('cms_draft_flag')
            ->where('id', $id)
            ->update(['statuses_id' => DB::raw('COALESCE(credits_applied_status, ' . (int) $fallback . ')')]);

        // The supplier can have delivered while the refused status was briefly stored. The
        // engine then saw a rejected order and announced nothing, so announce it now that the
        // order is Approved again. Once per delivery: the notifier keys on the order.
        $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);
        if ($order
            && (int) $order->statuses_id === Order::STATUS_APPROVED
            && $order->external_status === SupplierOrderResult::COMPLETED) {
            app(OrderOutcomeNotifier::class)->delivered($id, OrderOutcomeNotifier::TRIGGER_SUPPLIER_COMPLETED);
        }
    }

    /**
     * The money has already moved. With the sync queue driver a supplier error surfaces
     * here, and one bad order must not strand the rest of a bulk run. external_source is
     * already set, so Supplier health lists this order for a retry.
     */
    private function dispatchFulfillment(int $id): void
    {
        FulfillSupplierOrderJob::dispatchSafely($id);
    }

    /** One human sentence describing what a bulk run actually did. */
    private function bulkSummary(int $applied, int $unchanged, array $failures): string
    {
        $parts = [];

        if ($applied) {
            $parts[] = "{$applied} updated";
        }

        if ($unchanged) {
            $parts[] = "{$unchanged} already had that status";
        }

        if ($failures) {
            $parts[] = count($failures) . ' could not be changed — ' . implode('; ', array_slice($failures, 0, 3))
                . (count($failures) > 3 ? ' …' : '');
        }

        return $parts ? implode('. ', $parts) . '.' : 'Nothing to update.';
    }

    /**
     * Move credits to match the order's persisted status, exactly once.
     *
     * THE RACE THIS REPLACES
     * ----------------------
     * The old flow read the status *before* calling the vendor update:
     *
     *     $previousStatus = $order->statuses_id;              // unlocked read
     *     $this->cmsPageController->update(...);              // status written
     *     $this->updateUserCredits($id, $request->statuses_id, $previousStatus);
     *
     * Two admins acting on the same order both observed the same $previousStatus, so
     * both took the same branch and the refund (or re-debit) was applied twice. The
     * lockForUpdate inside the transaction serialised the writes but could not undo a
     * decision that had already been made from stale data. It also trusted
     * $request->statuses_id — unvalidated request input — rather than what was saved.
     *
     * FIVE INDEPENDENT DEFENCES NOW
     *   1. `credits_applied_status` is state read under the row lock, not captured
     *      before the vendor call.
     *   2. The decision uses the re-read persisted `statuses_id`, never the request.
     *   3. Lock order is fixed everywhere — order row first, then user — matching
     *      SupplierOrderFulfillment, so these paths cannot deadlock against each other.
     *   4. CreditLedger's UNIQUE idempotency_key, numbered per occurrence of a transition
     *      (CreditLedger::occurrenceKey), rejects a duplicate at the database level.
     *   5. total_purchases moves with the same delta, so it cannot drift from
     *      credits_balance.
     */
    private function applyStatusChange(int $orderId): ?StatusChangeOutcome
    {
        try {
            return DB::transaction(function () use ($orderId) {
                $order = Order::withoutGlobalScope('cms_draft_flag')
                    ->where('id', $orderId)
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    return null;
                }

                $applied = (int) ($order->credits_applied_status ?? Order::STATUS_PENDING);
                $current = (int) $order->statuses_id;

                if ($applied === $current) {
                    return null; // already settled — idempotent no-op
                }

                if ($order->external_status === SupplierOrderResult::FAILED
                    && $applied === Order::STATUS_REJECTED
                    && $current !== Order::STATUS_REJECTED) {
                    throw new SupplierFailedOrderException($applied);
                }

                // The supplier delivered it and the code is readable, so a refund would
                // give the goods away. An order still pending at the supplier stays
                // rejectable: that is how staff resolve a parked order. A goodwill refund
                // belongs on the user balance page, which records a reason.
                if ($order->external_status === SupplierOrderResult::COMPLETED
                    && $applied !== Order::STATUS_REJECTED
                    && $current === Order::STATUS_REJECTED) {
                    throw new StatusChangeRefusedException($applied, 'The supplier already delivered this order, so it cannot be rejected. For a goodwill refund, adjust the balance on the user page.');
                }

                // A soft-deleted customer still has a balance: the ledger moves on that
                // row, so restoring the account restores the right figure.
                $user = User::withTrashed()->where('id', $order->users_id)->lockForUpdate()->first();

                // An approval on a deleted account would charge or credit someone who can
                // no longer see it, and a supplier order would never be placed. Rejecting
                // still works, so the money can always go back.
                if ($user && $user->trashed() && $current === Order::STATUS_APPROVED && $applied !== Order::STATUS_APPROVED) {
                    throw new StatusChangeRefusedException($applied, 'This customer\'s account is deleted. Restore it from Deleted records before approving, or reject this record.');
                }

                if (!$user) {
                    // Orphaned order (orders.users_id is nullable and unenforced).
                    // Record that the status moved so we do not retry every save.
                    Log::warning('Order status settled with no owner row; no money moved', ['order_id' => $order->id]);
                    $order->credits_applied_status = $current;
                    $order->saveQuietly();

                    return null;
                }

                $total = (float) $order->total_price;
                $delta = $this->deltaFor($applied, $current, $total);

                // Rejected back to Pending takes the money again, which is a charge on an
                // account nobody can see. Same rule as the approval above.
                if ($user->trashed() && $delta < 0) {
                    throw new StatusChangeRefusedException($applied, 'This customer\'s account is deleted, and this change would charge it. Restore the account from Deleted records first.');
                }

                if ($delta < 0 && (float) $user->credits_balance < abs($delta)) {
                    throw new InsufficientCreditsException(
                        $applied,
                        (float) $user->credits_balance,
                        abs($delta)
                    );
                }

                if ($delta !== 0.0) {
                    CreditLedger::record(
                        $user,
                        $delta,
                        $delta > 0 ? CreditLedgerEntry::REASON_ORDER_REFUND : CreditLedgerEntry::REASON_ORDER_REDEBIT,
                        $order,
                        ['previous_status' => $applied, 'new_status' => $current],
                        CreditLedger::occurrenceKey("order:{$order->id}:{$applied}->{$current}")
                    );

                    // Lifetime spend moves opposite to the balance, in SQL so it can
                    // never disagree with what the ledger recorded.
                    DB::table('users')->where('id', $user->id)->update([
                        'total_purchases' => DB::raw('GREATEST(total_purchases + ' . number_format(-$delta, 4, '.', '') . ', 0)'),
                    ]);
                }

                // Fulfil only on a genuine transition INTO approved, and only for
                // a supplier order that has not already been placed.
                $shouldFulfill = $current === Order::STATUS_APPROVED
                    && $applied !== Order::STATUS_APPROVED
                    && blank($order->external_order_id)
                    && !$user->trashed()
                    && SupplierOrderFulfillment::isExternal($order);

                // Set now, not when the job runs: it is what puts an order that never gets
                // placed on the Supplier health list.
                if ($shouldFulfill) {
                    $order->external_source = SupplierOrderFulfillment::sourceOf($order);
                }

                // The reason belonged to the rejection being undone. Kept, a later supplier
                // failure would show it to the customer as if staff had written it for that.
                if ($applied === Order::STATUS_REJECTED) {
                    $order->rejected_reason = null;
                }

                $order->credits_applied_status = $current;
                $order->saveQuietly();

                return new StatusChangeOutcome(
                    from: $applied,
                    to: $current,
                    delta: $delta,
                    shouldFulfill: $shouldFulfill,
                );
            }, 3); // retry on deadlock
        } catch (DuplicateLedgerEntryException $e) {
            // Keys are unique per occurrence and the row lock serialises writers, so this
            // should not happen. If it does the money did not move, so the status must not
            // claim it did.
            Log::critical('Order status change hit a duplicate ledger key; status reverted', [
                'order_id' => $orderId,
                'key' => $e->idempotencyKey,
            ]);

            Order::withoutGlobalScope('cms_draft_flag')
                ->where('id', $orderId)
                ->whereNotNull('credits_applied_status')
                ->update(['statuses_id' => DB::raw('credits_applied_status')]);

            return null;
        }
    }

    /**
     * Tell the customer what was decided.
     *
     * Runs after the transaction has committed and never throws: the decision and the
     * credit movement are already durable, and an SMTP timeout must not be able to
     * undo them or fail the admin's save. Same contract as
     * Cms\CreditsController::notify().
     *
     * Driven by the StatusChangeOutcome — what actually happened under the row lock —
     * not by $request->statuses_id, so a no-op save sends nothing and a bulk run sends
     * exactly one message per order that genuinely moved.
     *
     * The approval mail deliberately does not quote a code. For a supplier order the
     * code does not exist yet at this point: FulfillSupplierOrderJob is dispatched from
     * the same commit and fills orders.code afterwards. It links to My Orders instead.
     */
    private function notify(StatusChangeOutcome $outcome, int $orderId, bool $notifyCustomer = true): void
    {
        if (!in_array($outcome->to, [Order::STATUS_APPROVED, Order::STATUS_REJECTED], true)) {
            return;
        }

        $notifier = app(OrderOutcomeNotifier::class);
        $adminId = auth('admin')->id();

        if ($outcome->to === Order::STATUS_REJECTED) {
            $notifier->rejected($orderId, OrderOutcomeNotifier::TRIGGER_ADMIN_REJECT, $notifyCustomer, $adminId);

            return;
        }

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($orderId);

        if (!$order) {
            return;
        }

        // Approving a supplier order only hands it to the supplier, so the customer is told
        // when the supplier delivers (SupplierOrderFulfillment) — unless it is already
        // delivered (rejected, delivered late, then re-approved). A manual product is
        // delivered by the approval itself. This is decided from the order, not from
        // $outcome->shouldFulfill, which is false on a re-approval.
        if (OrderOutcomeNotifier::isSupplierOrder($order)
            && $order->external_status !== SupplierOrderResult::COMPLETED) {
            return;
        }

        $notifier->delivered($orderId, OrderOutcomeNotifier::TRIGGER_ADMIN_APPROVE, $notifyCustomer, $adminId);
    }

    /**
     * Signed credit delta for a status transition.
     *
     * Credits are HELD (debited from the user) while an order is pending or approved,
     * and RELEASED (refunded) when it is rejected. Expressing it that way collapses
     * the original five hand-written branches — which had to be read carefully to
     * confirm they were exhaustive — into one rule that is exhaustive by construction.
     *
     *   held → released   refund      (+total)
     *   released → held   re-debit    (-total)
     *   otherwise         no movement (0)
     *
     * Placement itself already debited the user (OrderController::saveOrder), which is
     * why pending → approved moves nothing.
     */
    private function deltaFor(int $applied, int $current, float $total): float
    {
        $wasHeld = $applied !== Order::STATUS_REJECTED;
        $isHeld = $current !== Order::STATUS_REJECTED;

        if ($wasHeld === $isHeld) {
            return 0.0;
        }

        return $wasHeld ? $total : -$total;
    }
}
