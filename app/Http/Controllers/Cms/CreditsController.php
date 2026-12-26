<?php

namespace App\Http\Controllers\Cms;

use App\CreditLedgerEntry;
use App\CreditsTransfer;
use App\Http\Controllers\Controller;
use App\Http\Controllers\NotificationController;
use App\Models\User;
use App\Services\Credits\BalanceLimitException;
use App\Services\Credits\CreditLedger;
use App\Services\Credits\DuplicateLedgerEntryException;
use App\Services\Credits\InsufficientCreditsException;
use App\Services\Credits\StatusChangeOutcome;
use App\Services\Credits\StatusChangeRefusedException;
use App\Support\CmsDraftFlag;
use App\Support\CmsRecordVersion;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreditsController extends Controller
{
    /** @var CmsPageController */
    protected $cmsPageController;

    public function __construct(CmsPageController $cmsPageController)
    {
        $this->cmsPageController = $cmsPageController;
    }

    /**
     * Stream a top-up receipt from the PRIVATE disk.
     *
     * Without this the CMS cannot show a receipt at all. Receipts moved to the private
     * disk (they are bank/wallet screenshots carrying the customer's name, account
     * number and transfer reference — CreditsController::transferCreditRequest), but
     * the vendor's `image` field renders Storage::url() against the DEFAULT disk
     * (FILESYSTEM_DISK=public). The generated URL points at public/storage/receipts/,
     * which does not exist, so every receipt rendered as a broken image — while receipt
     * upload is the only way credits enter the system. Exactly the problem
     * Cms\KycController::document() solves for identity documents, and deliberately
     * the same shape so the two cannot drift.
     *
     * Authorisation is the `admin` middleware on the route group: these files are not
     * reachable without an admin session. The `public` fallback covers installations
     * where `php artisan uploads:privatize` has not been run yet.
     */
    public function receipt($id)
    {
        $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->findOrFail($id);

        $path = $transfer->receipt_image;

        abort_if(blank($path), 404, 'No receipt uploaded for this request.');

        foreach (['private', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path, null, [
                    // A payment receipt carries account details; never let an
                    // intermediary or the browser cache retain it.
                    'Cache-Control' => 'private, no-store, max-age=0',
                ]);
            }
        }

        abort(404, 'Receipt file is missing from storage.');
    }

    public function update(Request $request, $id)
    {
        $requestedLocale = $request->get('lang') ?? $request->getPreferredLanguage(['en', 'ar']);
        if (in_array($requestedLocale, ['en', 'ar'])) {
            app()->setLocale($requestedLocale);
        }

        $request->validate([
            'statuses_id' => ['required', Rule::in([
                CreditsTransfer::STATUS_APPROVED,
                CreditsTransfer::STATUS_REJECTED,
                CreditsTransfer::STATUS_PENDING,
            ])],
            // Checked here because the vendor only asks for a number.
            'amount' => ['sometimes', 'numeric', 'gt:0'],
        ]);

        // The vendor's draft flag skips its validation and nulls any field left out.
        CmsDraftFlag::strip($request);

        $before = null;

        // Held through the vendor save, so a settled row cannot change under this check.
        $redirect = DB::transaction(function () use ($request, $id, &$before) {
            // A form opened before a colleague decided would write the old status back and
            // reverse their decision.
            $current = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->whereKey($id)->lockForUpdate()->first();
            if ($current && CmsRecordVersion::isStale($request->input(CmsRecordVersion::FIELD), $current)) {
                throw ValidationException::withMessages([CmsRecordVersion::FIELD => [CmsRecordVersion::MESSAGE]]);
            }

            $before = $current ? (int) $current->statuses_id : null;

            // The customer list on the form leaves out deleted accounts, so the form of such
            // a top-up posts no owner and could not be saved at all, not even to reject it.
            if ($current && !$request->filled('users_id')) {
                $request->merge(['users_id' => $current->users_id]);
            }

            $this->protectSettledTransfer($request, (int) $id);

            return $this->cmsPageController->update($request, $id, 'credits-transfer', 'App\CreditsTransfer', self::class);
        });

        try {
            $outcome = $this->applyStatusChange((int) $id);
        } catch (InsufficientCreditsException|StatusChangeRefusedException $e) {
            CreditsTransfer::withoutGlobalScope('cms_draft_flag')
                ->where('id', $id)
                // Back to what the ledger reflects now, not to a value read before the refusal:
                // a colleague's decision can have settled in between.
                ->update(['statuses_id' => DB::raw('COALESCE(credits_applied_status, ' . (int) $e->revertTo . ')')]);

            throw ValidationException::withMessages(['statuses_id' => [$e->getMessage()]]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Anything else. The status was already saved, so left alone the top-up would
            // read Approved with nothing credited.
            $this->undoFailedStatus((int) $id, $before, $e);

            throw ValidationException::withMessages(['statuses_id' => [self::UNEXPECTED]]);
        }

        // Notification and email happen only when the money actually moved, and only
        // outside the transaction. Previously both were driven by the raw
        // $request->statuses_id, so they fired even when no credit change occurred,
        // and a mail failure could roll back the balance change.
        if ($outcome) {
            $this->notify($outcome, (int) $id);
        }

        return $redirect;
    }

    private const UNEXPECTED = 'The status could not be changed because of an unexpected error. Nothing was credited or taken back. Try again, and report it if it happens again.';

    /** Put the status back to what the ledger reflects after an error nobody planned for. */
    private function undoFailedStatus(int $id, ?int $before, \Throwable $e): void
    {
        Log::error('Top-up status change failed; status put back', ['transfer_id' => $id, 'exception' => $e]);

        CreditsTransfer::withoutGlobalScope('cms_draft_flag')
            ->where('id', $id)
            ->update(['statuses_id' => DB::raw('COALESCE(credits_applied_status, ' . (int) ($before ?? CreditsTransfer::STATUS_PENDING) . ')')]);
    }

    /**
     * Once a top-up has credited a customer, its owner and amount are the record of that
     * credit. A reversal is worked out from this row, so editing them made it debit an
     * uninvolved customer, or a different figure, with nothing to show why. A wrong
     * credit is corrected by rejecting the top-up, or on the user balance page.
     */
    private function protectSettledTransfer(Request $request, int $id): void
    {
        $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->where('id', $id)->lockForUpdate()->first();

        if (!$transfer || (int) $transfer->credits_applied_status !== CreditsTransfer::STATUS_APPROVED) {
            return;
        }

        $errors = [];

        if ($request->filled('users_id') && (int) $request->input('users_id') !== (int) $transfer->users_id) {
            $errors['users_id'] = ['This top-up has already credited its customer, so its owner cannot change.'];
        }

        if ($request->filled('amount') && round((float) $request->input('amount'), 2) !== round((float) $transfer->amount, 2)) {
            $errors['amount'] = ['This top-up has already credited its customer, so its amount cannot change.'];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // A field left out of the request would otherwise be written back as null.
        $request->merge(['users_id' => $transfer->users_id, 'amount' => $transfer->amount]);
    }

    /**
     * Approve or reject many top-ups at once.
     *
     * Routes through the same applyStatusChange() as the single-record path, so a
     * bulk approval credits users through the ledger with the same idempotency
     * guarantee — there is no parallel implementation of the money rules.
     *
     * One transaction per transfer: reversing an approval the user has already spent
     * should fail on that row alone, not abort the whole batch.
     */
    public function bulkStatus(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'string', 'max:10000'],
            'statuses_id' => ['required', Rule::in([
                CreditsTransfer::STATUS_APPROVED,
                CreditsTransfer::STATUS_REJECTED,
                CreditsTransfer::STATUS_PENDING,
            ])],
        ]);

        $ids = collect(explode(',', $data['ids']))
            ->map(fn ($id) => (int) trim($id))
            ->filter()
            ->unique()
            ->take(500)
            ->values();

        $status = (int) $data['statuses_id'];
        $applied = 0;
        $unchanged = 0;
        $failures = [];
        $outcomes = [];

        foreach ($ids as $id) {
            $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->find($id);

            if (!$transfer) {
                continue;
            }

            if ((int) $transfer->statuses_id === $status) {
                $unchanged++;
                continue;
            }

            $before = (int) $transfer->statuses_id;
            $transfer->statuses_id = $status;
            $transfer->saveQuietly();

            try {
                $outcome = $this->applyStatusChange($id);

                if ($outcome) {
                    $outcomes[$id] = $outcome;
                }

                $applied++;
            } catch (InsufficientCreditsException|StatusChangeRefusedException $e) {
                CreditsTransfer::withoutGlobalScope('cms_draft_flag')
                    ->where('id', $id)
                    // Back to what the ledger reflects now, not to a value read before the refusal:
                // a colleague's decision can have settled in between.
                ->update(['statuses_id' => DB::raw('COALESCE(credits_applied_status, ' . (int) $e->revertTo . ')')]);

                $failures[] = "#{$id}: " . $e->getMessage();
            } catch (\Throwable $e) {
                // One row that cannot be settled must not stop the run half way, with the
                // rows before it credited and their customers told nothing.
                $this->undoFailedStatus((int) $id, $before, $e);

                $failures[] = "#{$id}: " . self::UNEXPECTED;
            }
        }

        // Emails and notifications only after all the money has committed.
        foreach ($outcomes as $id => $outcome) {
            $this->notify($outcome, $id);
        }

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

        return back()->with('success', $parts ? implode('. ', $parts) . '.' : 'Nothing to update.');
    }

    /**
     * Credit or reverse a top-up to match its persisted status, exactly once.
     *
     * THE RACE THIS REPLACES
     * ----------------------
     * $previousStatus was read before the vendor update and then used as the guard,
     * so two admins approving the same pending transfer both saw PENDING and both
     * took the "credit the user" branch — the amount was added to the balance twice.
     * The lockForUpdate serialised the two writes without preventing the second
     * credit, because the decision predated the lock.
     *
     * Now the decision is made from `credits_applied_status` read under the lock, and
     * CreditLedger's UNIQUE idempotency_key rejects a duplicate at the database level
     * regardless.
     */
    private function applyStatusChange(int $transferId): ?StatusChangeOutcome
    {
        try {
            return DB::transaction(function () use ($transferId) {
                $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')
                    ->where('id', $transferId)
                    ->lockForUpdate()
                    ->first();

                if (!$transfer) {
                    return null;
                }

                $applied = (int) ($transfer->credits_applied_status ?? CreditsTransfer::STATUS_PENDING);
                $current = (int) $transfer->statuses_id;

                if ($applied === $current) {
                    return null; // already settled
                }

                // Lock order: record first, then user — same as Cms\OrdersController
                // and SupplierOrderFulfillment, so these paths cannot deadlock.
                // A soft-deleted customer still has a balance: the ledger moves on that
                // row, so restoring the account restores the right figure.
                $user = User::withTrashed()->where('id', $transfer->users_id)->lockForUpdate()->first();

                // An approval on a deleted account would charge or credit someone who can
                // no longer see it, and a supplier order would never be placed. Rejecting
                // still works, so the money can always go back.
                if ($user && $user->trashed() && $current === CreditsTransfer::STATUS_APPROVED && $applied !== CreditsTransfer::STATUS_APPROVED) {
                    throw new StatusChangeRefusedException($applied, 'This customer\'s account is deleted. Restore it from Deleted records before approving, or reject this record.');
                }

                if (!$user) {
                    Log::warning('Top-up status settled with no owner row; no money moved', ['transfer_id' => $transfer->id]);
                    $transfer->credits_applied_status = $current;
                    $transfer->saveQuietly();

                    return null;
                }

                $amount = (float) $transfer->amount;

                // A row saved before the amount rule existed, or edited outside this page.
                if ($amount <= 0 && $current === CreditsTransfer::STATUS_APPROVED) {
                    throw new StatusChangeRefusedException($applied, 'This top-up has no positive amount, so it cannot be approved. Correct the amount first.');
                }

                $delta = $this->deltaFor($applied, $current, $amount);

                // Reversing an approval takes money back. If the user has already
                // spent it, refuse rather than drive the balance negative — the old
                // code subtracted unconditionally.
                if ($delta < 0 && (float) $user->credits_balance < abs($delta)) {
                    throw new InsufficientCreditsException(
                        $applied,
                        (float) $user->credits_balance,
                        abs($delta)
                    );
                }

                if (CreditLedger::exceedsLimit($user, $delta)) {
                    throw new StatusChangeRefusedException($applied, (new BalanceLimitException())->getMessage());
                }

                if ($delta !== 0.0) {
                    CreditLedger::record(
                        $user,
                        $delta,
                        $delta > 0 ? CreditLedgerEntry::REASON_TOPUP_APPROVED : CreditLedgerEntry::REASON_TOPUP_REVERTED,
                        $transfer,
                        ['previous_status' => $applied, 'new_status' => $current],
                        CreditLedger::occurrenceKey("topup:{$transfer->id}:{$applied}->{$current}")
                    );

                    // received_amount tracks lifetime credited top-ups and moves with
                    // the balance, in SQL, so the two cannot diverge.
                    DB::table('users')->where('id', $user->id)->update([
                        'received_amount' => DB::raw('GREATEST(received_amount + ' . number_format($delta, 4, '.', '') . ', 0)'),
                    ]);
                }

                $transfer->credits_applied_status = $current;
                $transfer->saveQuietly();

                return new StatusChangeOutcome(from: $applied, to: $current, delta: $delta);
            }, 3);
        } catch (DuplicateLedgerEntryException $e) {
            // Keys are unique per occurrence and the row lock serialises writers, so this
            // should not happen. If it does the money did not move, so the status must not
            // claim it did.
            Log::critical('Credit transfer status change hit a duplicate ledger key; status reverted', [
                'transfer_id' => $transferId,
                'key' => $e->idempotencyKey,
            ]);

            CreditsTransfer::withoutGlobalScope('cms_draft_flag')
                ->where('id', $transferId)
                ->whereNotNull('credits_applied_status')
                ->update(['statuses_id' => DB::raw('credits_applied_status')]);

            return null;
        }
    }

    /**
     * Credits are HELD by the platform once a transfer is approved, and not otherwise.
     *
     *   not approved → approved   credit the user   (+amount)
     *   approved → not approved   take it back      (-amount)
     *   otherwise                 nothing
     */
    private function deltaFor(int $applied, int $current, float $amount): float
    {
        $wasCredited = $applied === CreditsTransfer::STATUS_APPROVED;
        $isCredited = $current === CreditsTransfer::STATUS_APPROVED;

        if ($wasCredited === $isCredited) {
            return 0.0;
        }

        return $isCredited ? $amount : -$amount;
    }

    /**
     * In-app notification plus, on approval, the confirmation email.
     *
     * Runs after the transaction has committed, so neither a mail failure nor a slow
     * SMTP handshake can roll back or delay a credit movement.
     */
    private function notify(StatusChangeOutcome $outcome, int $transferId): void
    {
        $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->find($transferId);

        if (!$transfer) {
            return;
        }

        if (in_array($outcome->to, [CreditsTransfer::STATUS_APPROVED, CreditsTransfer::STATUS_REJECTED], true)) {
            try {
                NotificationController::createCreditNotification(
                    $transfer->users_id,
                    $transferId,
                    $outcome->to,
                    $outcome->from,
                    $transfer->amount,
                    $transfer->rejected_reason
                );
            } catch (\Throwable $e) {
                Log::error('Credit status notification failed', ['transfer_id' => $transferId, 'exception' => $e]);
            }
        }

        $user = User::find($transfer->users_id);

        if (!$user || blank($user->email)) {
            return;
        }

        // Approval mails only when the money actually moved. Rejection mails on the
        // transition itself: a rejected top-up moves nothing (the credits were never
        // added), and until now it produced no email at all — the customer was left
        // with a request that had silently stopped existing.
        if ($outcome->to === CreditsTransfer::STATUS_APPROVED && $outcome->moneyMoved()) {
            $view = 'emails.credits_approved';
            $subjectKey = 'emails.subjects.credits_approved';
        } elseif ($outcome->to === CreditsTransfer::STATUS_REJECTED) {
            $view = 'emails.credits_rejected';
            $subjectKey = 'emails.subjects.credits_rejected';
        } else {
            return;
        }

        try {
            Mail::send($view, [
                'user' => $user,
                'amount' => $transfer->amount,
                'reason' => $transfer->rejected_reason,
            ], function ($message) use ($user, $subjectKey) {
                $message->to($user->email);
                // Was a hardcoded English string; the rest of the app's mail is localised.
                $message->subject(__($subjectKey));
            });
        } catch (\Throwable $e) {
            Log::error('Credits status email failed', ['transfer_id' => $transferId, 'exception' => $e]);
        }
    }
}
