<?php

namespace App\Services\Suppliers;

use App\CreditLedgerEntry;
use App\Models\User;
use App\Order;
use App\ProductsVariation;
use App\Services\Credits\CreditLedger;
use App\Services\Credits\DuplicateLedgerEntryException;
use App\Services\Orders\OrderOutcomeNotifier;
use App\Services\Suppliers\Contracts\ParksBeforeWrite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Places and tracks supplier orders for any local order whose product is
 * supplier-sourced. The right adapter is resolved from the order's
 * `external_source` via SupplierRegistry, so the same engine fulfils Yassen,
 * Swift, and future suppliers. Shared by FulfillSupplierOrderJob (placement on
 * approval) and the per-supplier check-orders commands (status polling).
 *
 * On a FAILED supplier outcome the customer's credits are refunded and the local
 * order is moved to REJECTED, mirroring the approved→rejected refund in
 * Cms\OrdersController::updateUserCredits.
 */
class SupplierOrderFulfillment
{
    /** Longer than the slowest supplier POST (60 s), so a held lock means a live attempt. */
    public const FULFILL_LOCK_SECONDS = 300;

    public function __construct(private SupplierRegistry $registry)
    {
    }

    /** The supplier that owns this order's variation, whether or not it was placed yet. */
    public static function sourceOf(Order $order): ?string
    {
        return ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->with(['product' => fn ($q) => $q->withoutGlobalScope('cms_draft_flag')])
            ->find($order->product_variation_id)
            ?->supplierSource();
    }

    /** Whether this local order is for a product from a registered supplier. */
    public static function isExternal(Order $order): bool
    {
        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->with(['product' => fn ($q) => $q->withoutGlobalScope('cms_draft_flag')])
            ->find($order->product_variation_id);

        if (!$variation || !$variation->external_id) {
            return false;
        }

        // From the variation itself: a mapped supplier category puts supplier
        // variations under an admin-made product with no external_source.
        $source = $variation->supplierSource();

        return $source !== null && app(SupplierRegistry::class)->has($source);
    }

    /**
     * Place the supplier order. Idempotent: a second call for an order that
     * already has a supplier order id is a no-op. Returns false only when another
     * worker holds the order's purchase lock, so nothing was decided here.
     */
    public function fulfill(Order $order): bool
    {
        // A worker and a Retry click can both get here, and most suppliers have no dedupe key,
        // so the check below has to happen once at a time and against the stored row.
        $lock = Cache::lock('supplier-fulfill:' . $order->id, self::FULFILL_LOCK_SECONDS);
        if (!$lock->get()) {
            return false; // another worker is placing this order right now: the caller tries again
        }

        try {
            // The caller's copy can be minutes old (a queued job, a retry click), so every
            // check is against the stored row.
            $stored = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)
                ->first(['id', 'statuses_id', 'external_order_id', 'external_status']);
            // The supplier refused it and the refund did not go through (this is the queue's next
            // attempt, or a Retry click). Refused is final: buying it again could deliver an
            // order whose refund is about to be paid. What is owed is the refund.
            if ($stored && $stored->external_status === SupplierOrderResult::FAILED) {
                if ((int) $stored->statuses_id === Order::STATUS_APPROVED) {
                    $this->retryRefund($order);
                }

                return true;
            }
            if (!$stored || $order->external_order_id || $stored->external_order_id) {
                return true; // already placed
            }
            if ($stored->external_status === SupplierOrderResult::COMPLETED) {
                return true; // staff recorded the delivery by hand: buying it now would deliver twice
            }
            if ((int) $stored->statuses_id !== Order::STATUS_APPROVED) {
                return true; // rejected (and refunded) since this was queued
            }

            $this->place($order);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function place(Order $order): void
    {
        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->with(['product' => fn ($q) => $q->withoutGlobalScope('cms_draft_flag')])
            ->find($order->product_variation_id);

        $source = $variation ? $variation->supplierSource() : null;
        // A supplier id on the variation (any mapped/imported row) or, as before,
        // on the parent product.
        if (!$source || (!$variation->external_id && !optional($variation->product)->external_id)) {
            return; // not a supplier product
        }

        $connector = $this->registry->get($source);
        if (!$connector) {
            return; // unknown supplier
        }

        // The supplier's switch is a master switch: off means nothing is bought from it. The
        // order stays Approved and unsent, which is what Supplier health lists for a retry
        // (after switching it back on) or a rejection that refunds the customer.
        if (!$connector->isEnabled()) {
            if (blank($order->external_source)) {
                $order->external_source = $source;
                $order->save();
            }
            Log::critical('Supplier is switched off: a paid, approved order was not sent', [
                'order_id' => $order->id,
                'source' => $source,
            ]);

            return;
        }

        $parked = $connector instanceof ParksBeforeWrite;
        if (!$this->claimForSending($order, $source, $parked)) {
            return; // staff settled it since fulfill() checked: nothing was sent
        }

        try {
            $result = $connector->placeOrder($order, $variation);
        } catch (SupplierApiException $e) {
            // A definite refusal: nothing was bought, so a retry may send it. Anything else
            // leaves the parked id in place, because the request may have gone through.
            //
            // One conditional update, never a save of this copy: while the request was open
            // staff can have marked the order delivered or rejected it. Writing NULL over that
            // erased the delivery, and the retry then bought the order again or refunded it.
            if ($parked) {
                Order::withoutGlobalScope('cms_draft_flag')->withTrashed()
                    ->whereKey($order->id)
                    ->where('external_order_id', $order->external_order_id)
                    ->where('external_status', SupplierOrderResult::PENDING)
                    ->update(['external_order_id' => null, 'external_status' => null]);

                $current = Order::withoutGlobalScope('cms_draft_flag')->withTrashed()->find($order->id);
                if ($current) {
                    $order->setRawAttributes($current->getAttributes(), true);
                }
            }

            Log::error('Supplier placeOrder failed', [
                'order_id' => $order->id,
                'source' => $source,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->applyStatus($order, $this->storeResult($order, $result, true));
    }

    /**
     * Mark the order as being sent, if it still may be. Check and write are one step under the
     * row lock: written with no condition, this put "pending" over a delivery staff had just
     * recorded, and an order they had just rejected and refunded was bought.
     */
    private function claimForSending(Order $order, string $source, bool $parked): bool
    {
        return DB::transaction(function () use ($order, $source, $parked) {
            $locked = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)->lockForUpdate()->first();

            if (!$locked
                || (int) $locked->statuses_id !== Order::STATUS_APPROVED
                || filled($locked->external_order_id)
                || in_array($locked->external_status, [SupplierOrderResult::COMPLETED, SupplierOrderResult::FAILED], true)) {
                return false;
            }

            // Persist the dedupe uuid + source up front so a retry reuses them.
            if (!$locked->external_order_uuid) {
                $locked->external_order_uuid = (string) Str::uuid();
            }
            $locked->external_source = $source;
            // What "pending at the supplier for days" is counted from (OrdersNeedingStaff).
            $locked->supplier_sent_at = now();

            if ($parked) {
                $locked->external_order_id = SupplierOrderResult::PARKED_ID_PREFIX . $locked->external_order_uuid;
                $locked->external_status = SupplierOrderResult::PENDING;
            }
            $locked->save();

            $order->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * For a connector that reads from its supplier before it buys: call this right before the
     * purchase request. The read can take seconds, in which staff can have rejected the order or
     * marked it delivered.
     *
     * Throws the "nothing was bought" exception, so the parked id is released and the job's next
     * try looks again. That matters when a rejection was taken back meanwhile.
     */
    public static function assertStillToSend(Order $order): void
    {
        $stored = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)
            ->first(['id', 'statuses_id', 'external_order_id', 'external_status']);

        if (!$stored
            || (int) $stored->statuses_id !== Order::STATUS_APPROVED
            || $stored->external_status === SupplierOrderResult::COMPLETED
            || (string) $stored->external_order_id !== (string) $order->external_order_id) {
            throw new SupplierApiException("Order #{$order->id} was settled while its purchase was being prepared: nothing was sent.");
        }
    }

    /**
     * Write a supplier answer onto the order as it is now, under its row lock, and bring the
     * caller's copy up to date. Returns the supplier status the row held before, or false when a
     * poll's answer is about a purchase the order no longer holds, or is only what the poll had
     * read from the order itself. Nothing was written then.
     *
     * The caller read the order before the supplier request. While that request was open staff
     * can have marked the order delivered, or rejected and refunded it. Saving the caller's copy
     * put `failed` over a recorded delivery (which then refunded a delivered order), and the
     * decision that followed read the status from before the request.
     */
    private function storeResult(Order $order, SupplierOrderResult $result, bool $placing): string|false|null
    {
        // A connector hands the delivered code back by setting it on the caller's copy.
        $code = $order->isDirty('code') ? $order->getAttributes()['code'] : null;

        // Bycel gives the order's own values back while a purchase is still being sent. Written,
        // they put "pending" over a refusal the job had stored since, and erased its reason.
        // Only "pending": Abandon stores "failed" and sends it through here to pay the refund.
        $nothingNew = !$placing && $code === null
            && $result->status === SupplierOrderResult::PENDING
            && $order->getOriginal('external_status') === SupplierOrderResult::PENDING
            && $result->raw === (array) $order->getOriginal('external_response');

        $flagged = null;
        $secondCode = false;
        $byHand = false;

        $previous = DB::transaction(function () use ($order, $result, $placing, $code, $nothingNew, &$flagged, &$secondCode, &$byHand) {
            $locked = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)->lockForUpdate()->first();
            if (!$locked) {
                return $order->getOriginal('external_status');
            }

            if ($nothingNew || (!$placing && self::isAnotherPurchase($order, $locked))) {
                $order->setRawAttributes($locked->getAttributes(), true);

                return false;
            }

            $previous = $locked->external_status;
            $byHand = !empty(((array) $locked->external_response)[SupplierOrderResult::BY_HAND]);

            if ($previous === SupplierOrderResult::COMPLETED && $result->status !== SupplierOrderResult::COMPLETED) {
                // Delivered stays delivered: staff recorded it, or an earlier answer did. Going
                // back would lift the guard that refuses to refund what the customer received.
                if ($result->status === SupplierOrderResult::FAILED) {
                    Log::critical('Supplier reports a failure for an order already recorded as delivered: nothing was refunded, check it with the supplier', [
                        'order_id' => $locked->id,
                        'source' => $locked->external_source,
                        'external_order_id' => $locked->external_order_id,
                    ]);
                }
                if ($placing && $result->externalOrderId) {
                    $locked->external_order_id = $result->externalOrderId;
                    $locked->save();
                }
            } else {
                $status = $result->status ?: $locked->external_status;
                $raw = $result->raw + ($byHand ? [SupplierOrderResult::BY_HAND => true] : []);

                // A code product is delivered when the customer can read the code. "Completed"
                // with nothing to hand over is held for a person instead of being announced.
                // Not when the row is already delivered: staff may have handed the code over
                // by phone, and the poll must not reopen what they closed.
                if ($status === SupplierOrderResult::COMPLETED
                    && $previous !== SupplierOrderResult::COMPLETED
                    && blank($code ?? $locked->getRawOriginal('code'))
                    && $this->sellsCodes($locked)) {
                    $status = SupplierOrderResult::PENDING;
                    $raw = [SupplierOrderResult::NEEDS_REVIEW => 'completed_without_code'] + $raw;
                }

                if ($status === SupplierOrderResult::PENDING
                    && !empty($raw[SupplierOrderResult::NEEDS_REVIEW])
                    && empty(((array) $locked->external_response)[SupplierOrderResult::NEEDS_REVIEW])) {
                    $flagged = (string) $raw[SupplierOrderResult::NEEDS_REVIEW];
                }

                // Already delivered with a code: that is the one the customer was given. Staff can
                // have typed it while this answer was on its way.
                $stored = $locked->getRawOriginal('code');
                $keepsCode = $code !== null && $previous === SupplierOrderResult::COMPLETED && filled($stored);
                if ($keepsCode && !self::holdsCodes((string) $stored, $code)) {
                    $raw = [SupplierOrderResult::UNUSED_CODE => $code] + $raw;
                    $secondCode = true;
                }

                if ($placing) {
                    $locked->external_order_id = $result->externalOrderId ?: null;
                }
                $locked->external_status = $status;
                $locked->external_response = $raw;
                if ($code !== null && !$keepsCode) {
                    $locked->code = $code;
                }
                $locked->save();
            }

            $order->setRawAttributes($locked->getAttributes(), true);

            return $previous;
        });

        // Past the last check a purchase cannot be stopped, and the order stays delivered, so
        // without this nobody learns that the item was also bought.
        if ($placing && !$secondCode && $byHand
            && $previous === SupplierOrderResult::COMPLETED
            && $result->status !== SupplierOrderResult::FAILED) {
            Log::critical('A purchase was sent for an order already recorded as delivered: the shop may have paid for it twice, check it with the supplier', [
                'order_id' => $order->id,
                'source' => $order->external_source,
                'external_order_id' => $order->external_order_id,
            ]);
        }

        // Once, when the flag first appears. The order is on the Supplier health list from now.
        if ($flagged !== null) {
            Log::critical('Supplier order needs a person: it is listed on Supplier health', [
                'order_id' => $order->id,
                'source' => $order->external_source,
                'reason' => $flagged,
            ]);
        }

        if ($secondCode) {
            Log::critical('Supplier delivered a second code for an order that already had one: the customer keeps the first, and the shop paid for both', [
                'order_id' => $order->id,
                'source' => $order->external_source,
                'external_order_id' => $order->external_order_id,
                'kept_in' => 'orders.external_response.' . SupplierOrderResult::UNUSED_CODE,
            ]);
        }

        return $previous;
    }

    /**
     * Whether the order moved on since a poll read it: its purchase was refused and the order
     * released for another try, or that try is already on its way. A retry can reuse the same
     * supplier id (Bycel does), so the send time counts too. Acting on the old answer refunded
     * an order the job was about to buy, or was buying.
     */
    private static function isAnotherPurchase(Order $polled, Order $locked): bool
    {
        if (blank($locked->external_order_id) && blank($locked->external_status)) {
            return true;
        }

        $sentAt = fn (Order $o) => $o->supplier_sent_at ? \Illuminate\Support\Carbon::parse($o->supplier_sent_at)->getTimestamp() : null;

        return (string) $polled->external_order_id !== (string) $locked->external_order_id
            || $sentAt($polled) !== $sentAt($locked);
    }

    /** The text of a stored code, so the same code in other markup is not taken for a second one. */
    private static function codeText(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_ireplace('</li>', ' </li>', $html)));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Whether a stored code already shows every code of another one, whatever is written around
     * it and however it is grouped: staff type "9917 9836 6967" for 991798366967. Whole groups
     * only, so a longer code that contains this one stays another code.
     */
    private static function holdsCodes(string $stored, string $codeHtml): bool
    {
        if (self::codeText($stored) === self::codeText($codeHtml)) {
            return true;
        }

        $groups = fn (string $html) => preg_split('/[^\p{L}\p{N}]+/u', self::codeText($html), -1, PREG_SPLIT_NO_EMPTY);

        preg_match_all('~<li>(.*?)</li>~s', $codeHtml, $items);
        $missing = array_flip(array_map(fn ($item) => implode('', $groups($item)), $items[1]));
        if ($missing === [] || isset($missing[''])) {
            return false;
        }
        $longest = max(array_map('strlen', array_map('strval', array_keys($missing))));

        foreach (explode('</li>', $stored) as $line) {
            $words = $groups($line);
            for ($from = 0; $from < count($words); $from++) {
                $run = '';
                for ($i = $from; $i < count($words) && strlen($run) < $longest; $i++) {
                    $run .= $words[$i];
                    unset($missing[$run]);
                }
            }
        }

        return $missing === [];
    }

    /** Whether the order is for a product whose delivery is a code the customer reads. */
    private function sellsCodes(Order $order): bool
    {
        $productId = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->whereKey($order->product_variation_id)->value('product_id');

        return $productId !== null
            && (int) \App\Product::withoutGlobalScope('cms_draft_flag')->whereKey($productId)->value('product_type_id') === \App\Product::TYPE_CODE;
    }

    /**
     * Whether a variation belongs to a supplier whose switch is off. Checkout refuses these
     * before the debit: the order could not be sent, so the money would only be held.
     */
    public static function supplierIsOff(ProductsVariation $variation): bool
    {
        $source = $variation->supplierSource();
        if (!$source || (blank($variation->external_id) && blank(optional($variation->product)->external_id))) {
            return false;
        }

        $connector = app(SupplierRegistry::class)->get($source);

        return $connector !== null && !$connector->isEnabled();
    }

    /** Poll the supplier for the current status of an already-placed order. */
    public function refreshStatus(Order $order): void
    {
        $connector = $this->registry->get($order->external_source);
        if (!$connector) {
            return;
        }
        if (!$order->external_order_uuid && !$order->external_order_id) {
            return;
        }

        $result = $connector->checkOrder($order);

        $previous = $this->storeResult($order, $result, false);
        if ($previous === false) {
            return;
        }

        $this->applyStatus($order, $previous);
    }

    /**
     * React to a freshly stored supplier status: refund on FAILED, and tell a
     * reseller (order webhook) the first time it turns COMPLETED. For a supplier
     * order that is the moment it is really delivered — the CMS/API approval
     * before it only handed it to the supplier.
     */
    private function applyStatus(Order $order, ?string $previous = null): void
    {
        if ($order->external_status === SupplierOrderResult::FAILED
            && (int) $order->statuses_id !== Order::STATUS_REJECTED) {
            try {
                $this->refund($order);
            } catch (\Throwable $e) {
                // The refusal is already saved, so no poll looks at this order again.
                // orders:retry-refunds does.
                Log::critical('Supplier refund failed: the customer is still charged, it will be tried again', [
                    'order_id' => $order->id,
                    'source' => $order->external_source,
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }

            return;
        }

        if ($order->external_status === SupplierOrderResult::COMPLETED
            && $previous !== SupplierOrderResult::COMPLETED
            && (int) $order->statuses_id === Order::STATUS_APPROVED) {
            // The supplier really delivered: this, not the admin's approval, is when the
            // customer is told (and a reseller's webhook fires).
            app(OrderOutcomeNotifier::class)->delivered((int) $order->id, OrderOutcomeNotifier::TRIGGER_SUPPLIER_COMPLETED);
        }

        // The supplier delivered something the customer has already been refunded for. The code
        // stays hidden from them (App\Order::toArray), but someone needs to reconcile this.
        if ($order->external_status === SupplierOrderResult::COMPLETED
            && $previous !== SupplierOrderResult::COMPLETED
            && (int) $order->statuses_id !== Order::STATUS_APPROVED) {
            Log::critical('Supplier order completed after the order was rejected — reconcile manually', [
                'order_id' => $order->id,
                'source' => $order->external_source,
                'external_order_id' => $order->external_order_id,
            ]);
        }
    }

    /**
     * Record that the supplier delivered, outside the normal poll: a staff member
     * confirmed it by hand (Supplier health) or a Bycel purchase was assigned to the
     * order. Optionally stores the delivered code and supplier id. With no supplier id it is a
     * delivery by hand (SupplierOrderResult::BY_HAND).
     *
     * No status precondition, so a Bycel PIN can still be recorded on an order that was
     * rejected meanwhile (staff reconcile it and re-approve). Returns the external status
     * it replaced, or null when nothing changed because it was already COMPLETED.
     */
    public function recordDelivery(Order $order, ?string $codeHtml = null, ?string $externalOrderId = null): ?string
    {
        return DB::transaction(function () use ($order, $codeHtml, $externalOrderId) {
            $locked = Order::withoutGlobalScope('cms_draft_flag')->where('id', $order->id)->lockForUpdate()->first();

            if (!$locked || $locked->external_status === SupplierOrderResult::COMPLETED) {
                return null;
            }

            $previous = (string) $locked->external_status;

            if ($codeHtml !== null) {
                $locked->code = $codeHtml;
            }
            if ($externalOrderId !== null) {
                $locked->external_order_id = $externalOrderId;
            } else {
                $locked->external_response = [SupplierOrderResult::BY_HAND => true] + (array) $locked->external_response;
            }
            $locked->external_status = SupplierOrderResult::COMPLETED;
            $locked->save();

            $order->setRawAttributes($locked->getAttributes(), true);

            return $previous;
        });
    }

    /**
     * Put a delivered code on an order that is already recorded as delivered: staff closed it
     * without one, and the purchase they had given up on turned out to have gone through.
     *
     * Returns 'stored', 'same' when the order already has this code, 'kept' when it has another
     * one (the customer was given that, so the new one is only kept for staff), or null when the
     * order is not recorded as delivered. The customer is not told again.
     */
    public function addCodeToDelivered(Order $order, string $codeHtml, string $externalOrderId): ?string
    {
        return DB::transaction(function () use ($order, $codeHtml, $externalOrderId) {
            $locked = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)->lockForUpdate()->first();

            if (!$locked || $locked->external_status !== SupplierOrderResult::COMPLETED) {
                return null;
            }

            $stored = $locked->getRawOriginal('code');
            if (filled($stored) && self::holdsCodes((string) $stored, $codeHtml)) {
                return 'same';
            }

            if (filled($stored)) {
                $locked->external_response = [SupplierOrderResult::UNUSED_CODE => $codeHtml] + (array) $locked->external_response;
            } else {
                $locked->code = $codeHtml;
                $locked->external_order_id = $externalOrderId;
            }
            $locked->save();

            return filled($stored) ? 'kept' : 'stored';
        });
    }

    /**
     * recordDelivery() plus the customer message. The customer is told only when the
     * order is Approved: a Rejected order that the supplier delivered anyway gets its
     * message when staff re-approve it (OrdersController::notify sees COMPLETED).
     */
    public function markCompleted(
        Order $order,
        string $trigger,
        bool $notifyCustomer = true,
        ?int $adminId = null,
        ?string $codeHtml = null,
        ?string $externalOrderId = null
    ): bool {
        if ($this->recordDelivery($order, $codeHtml, $externalOrderId) === null) {
            return false;
        }

        if ((int) $order->statuses_id === Order::STATUS_APPROVED) {
            app(OrderOutcomeNotifier::class)->delivered((int) $order->id, $trigger, $notifyCustomer, $adminId);
        } else {
            Log::critical('Supplier order completed after the order was rejected — reconcile manually', [
                'order_id' => $order->id,
                'source' => $order->external_source,
                'external_order_id' => $order->external_order_id,
            ]);
        }

        return true;
    }

    /**
     * Pay a refund that failed when the supplier refused the order. Safe to repeat: refund()
     * decides on the locked row and its ledger key allows one refund per occurrence.
     *
     * Returns whether the order is Rejected (so settled) afterwards. False means it was left for
     * staff, see heldForStaff().
     */
    public function retryRefund(Order $order): bool
    {
        $this->refund($order, true);

        return (int) Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)->value('statuses_id') === Order::STATUS_REJECTED;
    }

    /**
     * Whether staff may already have given this order's money back on the balance page, which
     * leaves no trace on the order. An automatic refund would then pay twice, so a person decides.
     *
     * Orders sent before `supplier_sent_at` existed can have been failing unnoticed for months.
     */
    public static function heldForStaff(Order $order): bool
    {
        if (!$order->supplier_sent_at) {
            return true;
        }

        return CreditLedgerEntry::where('user_id', $order->users_id)
            ->whereIn('reason', [CreditLedgerEntry::REASON_ADMIN_ADJUSTMENT, CreditLedgerEntry::REASON_CORRECTION])
            ->where('amount', '>', 0)
            ->where('created_at', '>=', $order->supplier_sent_at)
            ->exists();
    }

    private function refund(Order $order, bool $retry = false): void
    {
        try {
            $refunded = DB::transaction(function () use ($order, $retry) {
            $locked = Order::withoutGlobalScope('cms_draft_flag')->where('id', $order->id)->lockForUpdate()->first();
            if (!$locked || (int) $locked->statuses_id === Order::STATUS_REJECTED) {
                return null;
            }

            // Decided on the locked row, never on the caller's copy: a delivery recorded since
            // (staff, or a Bycel claim) wins, because the customer has the goods.
            if ($locked->external_status === SupplierOrderResult::COMPLETED) {
                Log::critical('Supplier refund stopped: the order is already recorded as delivered', [
                    'order_id' => $locked->id,
                    'source' => $locked->external_source,
                ]);

                return null;
            }

            // A retry works from a list read earlier; only a refusal that still stands is owed one.
            if ($retry && $locked->external_status !== SupplierOrderResult::FAILED) {
                return null;
            }

            // An admin can have set this Approved after it was rejected and refunded, and the
            // ledger has not settled that yet. The money is already back, so only the status
            // moves. A NULL applied status reads as Pending, meaning held.
            $alreadyRefunded = (int) $locked->credits_applied_status === Order::STATUS_REJECTED;

            $user = $alreadyRefunded ? null : User::withTrashed()->where('id', $locked->users_id)->lockForUpdate()->first();

            // Under the customer's row lock, which a balance adjustment also takes.
            if ($retry && !$alreadyRefunded && self::heldForStaff($locked)) {
                return null;
            }

            if ($user) {
                // Through the ledger rather than `$user->credits_balance += …`:
                // that was float arithmetic with no audit record, so a supplier
                // failure silently changed a balance with nothing to show for it.
                // The idempotency key makes a re-run of this job a no-op instead of
                // a second refund.
                CreditLedger::record(
                    $user,
                    (float) $locked->total_price,
                    CreditLedgerEntry::REASON_SUPPLIER_REFUND,
                    $locked,
                    [
                        'external_source' => $locked->external_source,
                        'external_status' => $locked->external_status,
                    ],
                    CreditLedger::occurrenceKey("order:{$locked->id}:supplier_refund"),
                    CreditLedgerEntry::ACTOR_SYSTEM
                );

                DB::table('users')->where('id', $user->id)->update([
                    'total_purchases' => DB::raw('GREATEST(total_purchases - ' . number_format((float) $locked->total_price, 4, '.', '') . ', 0)'),
                ]);
            }

            $locked->statuses_id = Order::STATUS_REJECTED;
            // The supplier failed it. Text staff left in the field is not the reason.
            $locked->rejected_reason = null;
            // Keep the ledger's view of this order in step, so a later CMS status
            // change does not think it still owes a refund.
            $locked->credits_applied_status = Order::STATUS_REJECTED;
            $locked->save();

            $order->statuses_id = Order::STATUS_REJECTED;

                return $locked;
            });
        } catch (DuplicateLedgerEntryException $e) {
            // This refund was already applied — the job retried, or the order-status
            // poll and a CMS rejection raced. The transaction rolled back, so nothing
            // is half-done and the customer was refunded exactly once.
            Log::info('Supplier refund already applied, skipping', [
                'order_id' => $order->id,
                'key' => $e->idempotencyKey,
            ]);

            return;
        }

        // Tell the customer (in-app and email) that the supplier could not deliver and the
        // credits were returned, and a reseller by webhook. Only on the real transition.
        if ($refunded) {
            app(OrderOutcomeNotifier::class)->rejected((int) $refunded->id, OrderOutcomeNotifier::TRIGGER_SUPPLIER_FAILED);
        }
    }
}
