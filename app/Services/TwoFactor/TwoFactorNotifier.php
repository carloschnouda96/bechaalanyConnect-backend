<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Security mail about a customer's second factor. Always to the stored address, always after the response. */
class TwoFactorNotifier
{
    public function enabled(User $user): void
    {
        $this->send($user, 'two-factor-enabled');
    }

    public function disabled(User $user): void
    {
        $this->send($user, 'two-factor-disabled');
    }

    public function recoveryUsed(User $user, int $left): void
    {
        $this->send($user, 'two-factor-recovery-used', ['left' => $left]);
    }

    public function resetByStaff(User $user): void
    {
        $this->send($user, 'two-factor-reset-by-staff');
    }

    public function manyFailures(User $user): void
    {
        $this->send($user, 'two-factor-failures');
    }

    private function send(User $user, string $template, array $data = []): void
    {
        $key = str_replace('-', '_', $template);
        dispatch(function () use ($user, $template, $key, $data) {
            try {
                Mail::send('emails.' . $template, ['user' => $user] + $data, function ($message) use ($user, $key) {
                    $message->to($user->email)->subject(__('emails.subjects.' . $key));
                });
            } catch (\Throwable $e) {
                Log::error('Two-factor notification failed', ['template' => $template, 'exception' => $e->getMessage()]);
            }
        })->afterResponse();
    }
}
