<?php

namespace App\Jobs;

use App\CreditsTransfer;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;

/**
 * Tells a customer what staff decided on their top-up or their identity documents.
 *
 * Queued, so one refused connection to the mail server no longer loses the message. The
 * record is read when the mail is sent, and the mail is dropped when staff have since
 * decided otherwise: a retry can run an hour later, and "rejected" must not arrive after
 * "approved". Mail goes to the owner's stored address, never to a value from a request.
 */
class SendDecisionMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Localizable, Queueable, SerializesModels;

    public const TOP_UP = 'top_up';
    public const KYC = 'kyc';

    public int $tries = 5;

    /** @param  string  $kind  self::TOP_UP (id of the transfer) or self::KYC (id of the user) */
    public function __construct(public string $kind, public int $id, public int $status)
    {
        $this->afterCommit();
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 1800, 3600];
    }

    public function handle(): void
    {
        [$user, $current, $data] = $this->kind === self::TOP_UP ? $this->topUp() : $this->documents();

        if (!$user || blank($user->email) || $current !== $this->status) {
            return;
        }

        $template = match ([$this->kind, $this->status]) {
            [self::TOP_UP, CreditsTransfer::STATUS_APPROVED] => ['emails.credits_approved', 'credits_approved'],
            [self::TOP_UP, CreditsTransfer::STATUS_REJECTED] => ['emails.credits_rejected', 'credits_rejected'],
            [self::KYC, User::VERIFICATION_APPROVED] => ['emails.kyc-approved', 'kyc_approved'],
            [self::KYC, User::VERIFICATION_REJECTED] => ['emails.kyc-rejected', 'kyc_rejected'],
            default => null,
        };

        if (!$template) {
            return;
        }

        // Customers have no saved language: the site's own, whoever triggered the mail.
        $this->withLocale(config('app.default_locale'), fn () => Mail::send($template[0], ['user' => $user] + $data,
            fn ($message) => $message->to($user->email)->subject(__("emails.subjects.{$template[1]}"))));
    }

    public function failed(\Throwable $e): void
    {
        Log::error('Decision mail failed', ['kind' => $this->kind, 'id' => $this->id, 'exception' => $e]);
    }

    /** @return array{?User, ?int, array<string, mixed>} */
    private function topUp(): array
    {
        $transfer = CreditsTransfer::withoutGlobalScope('cms_draft_flag')->find($this->id);

        return $transfer
            ? [User::find($transfer->users_id), (int) $transfer->statuses_id, ['amount' => $transfer->amount, 'reason' => $transfer->rejected_reason]]
            : [null, null, []];
    }

    /** @return array{?User, ?int, array<string, mixed>} */
    private function documents(): array
    {
        $user = User::find($this->id);

        return [$user, $user ? (int) $user->verification_statuses_id : null, []];
    }
}
