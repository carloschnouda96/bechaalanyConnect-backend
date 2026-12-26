<?php

namespace App\Services\Cms;

use App\AdminTwoFactor;
use App\AdminTwoFactorEvent;
use App\Services\TwoFactor\QrCodeSvg;
use App\Services\TwoFactor\RecoveryCodes;
use App\Services\TwoFactor\Totp;
use App\Services\TwoFactor\TwoFactorVerifier;
use App\Services\TwoFactor\VerificationResult;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Policy and state for CMS admin two-factor. Mirrors the storefront StorefrontTwoFactor. */
class AdminTwoFactorService
{
    private const PENDING_MINUTES = 60;

    public function __construct(
        private Totp $totp,
        private RecoveryCodes $recovery,
        private QrCodeSvg $qr,
        private TwoFactorVerifier $verifier,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) config('admin_two_factor.enabled');
    }

    public function enforced(): bool
    {
        return $this->enabled() && (bool) config('admin_two_factor.enforced');
    }

    public function find(Admin $admin): ?AdminTwoFactor
    {
        return AdminTwoFactor::where('admin_id', $admin->id)->whereNotNull('confirmed_at')->first();
    }

    public function isEnrolled(Admin $admin): bool
    {
        return (bool) $this->find($admin);
    }

    /** A second factor is asked for when the switch is on and the admin is enrolled or must be. */
    public function isRequiredFor(Admin $admin): bool
    {
        return $this->enabled() && ($this->enforced() || $this->isEnrolled($admin));
    }

    /** Binds a session to the admin's current second-factor state. Any change in it ends other sessions. */
    public function stamp(Admin $admin): string
    {
        $row = $this->find($admin);

        return hash_hmac('sha256', 'admin|' . $admin->id . '|' . ($row ? $row->session_epoch : 'none'), (string) config('app.key'));
    }

    /** @return array{secret: string, uri: string, qr: string} */
    public function beginSetup(Admin $admin): array
    {
        $row = AdminTwoFactor::where('admin_id', $admin->id)->whereNull('confirmed_at')->first();
        if (!$row || $row->created_at->lt(now()->subMinutes(self::PENDING_MINUTES))) {
            AdminTwoFactor::where('admin_id', $admin->id)->whereNull('confirmed_at')->delete();
            $row = AdminTwoFactor::create(['admin_id' => $admin->id, 'secret' => $this->totp->generateSecret()]);
        }
        $uri = $this->totp->provisioningUri((string) config('admin_two_factor.issuer'), $admin->email, (string) $row->secret);

        return ['secret' => (string) $row->secret, 'uri' => $uri, 'qr' => $this->qr->dataUri($uri)];
    }

    /** @return string[]|null plaintext recovery codes, shown once */
    public function confirm(Admin $admin, string $code): ?array
    {
        return DB::transaction(function () use ($admin, $code) {
            $row = AdminTwoFactor::where('admin_id', $admin->id)->whereNull('confirmed_at')->lockForUpdate()->first();
            if (!$row) {
                return null;
            }
            $step = $this->totp->verifyAt((string) $row->secret, trim($code), null);
            if ($step === null) {
                return null;
            }
            $codes = $this->recovery->generate();
            $row->forceFill([
                'confirmed_at' => now(),
                'last_used_timestep' => $step,
                'recovery_codes' => $codes['hashes'],
                'recovery_codes_generated_at' => now(),
                'session_epoch' => $row->session_epoch + 1,
            ])->save();

            return $codes['plain'];
        });
    }

    public function verify(Admin $admin, string $input): VerificationResult
    {
        $row = $this->find($admin);

        return $row ? $this->verifier->verify($row, $input) : VerificationResult::failed();
    }

    /**
     * For forms that accept an authenticator code only. A recovery code is refused before it is
     * looked at: verify() would use it up and end the admin's sessions, then the form would
     * refuse it anyway.
     */
    public function verifyAuthenticator(Admin $admin, string $input): VerificationResult
    {
        return preg_match('/^\d{6}$/', trim($input)) ? $this->verify($admin, $input) : VerificationResult::failed();
    }

    /** @return string[] */
    public function regenerate(Admin $admin): array
    {
        $codes = $this->recovery->generate();
        $this->find($admin)->replaceRecoveryHashes($codes['hashes']);
        $this->find($admin)->forceFill(['recovery_codes_generated_at' => now()])->save();

        return $codes['plain'];
    }

    /** Removes the second factor: every session of that admin loses its stamp. */
    public function disable(Admin|int $admin): void
    {
        AdminTwoFactor::where('admin_id', $admin instanceof Admin ? $admin->id : $admin)->delete();
    }

    /** Opens the real session. The stamp is read AFTER any change a recovery code just made. */
    public function completeLogin(Admin $admin)
    {
        Auth::guard('admin')->login($admin);
        session()->regenerate();
        session()->forget('admin_2fa_pending');
        // With the switch off no second factor was asked for, so this session gets no stamp:
        // EnforceAdminTwoFactor ends it as soon as the switch is back on.
        $this->enabled()
            ? session()->put('admin_2fa_stamp', $this->stamp($admin))
            : session()->forget('admin_2fa_stamp');

        // The vendor cookie CmsAdminMiddleware still reads.
        return redirect()->intended(route('admin-home'))->withCookie(Cookie::make('hellotree_cms_login_date', (string) now(), 120));
    }

    /** Re-stamps the current session after the admin changed their own second factor. */
    public function restampCurrentSession(Admin $admin): void
    {
        session()->put('admin_2fa_stamp', $this->stamp($admin));
        session()->migrate(true);
    }

    public function notify(Admin $admin, string $template, array $data = []): void
    {
        $ip = request()->ip();
        dispatch(function () use ($admin, $template, $data, $ip) {
            try {
                Mail::send('emails.' . $template, ['admin' => $admin, 'ip' => $ip, 'at' => now()->toDateTimeString()] + $data, function ($m) use ($admin, $template) {
                    $m->to($admin->email)->subject(config('app.name') . ' CMS: ' . str_replace('-', ' ', preg_replace('/^admin-two-factor-/', 'two-factor ', $template)));
                });
            } catch (\Throwable $e) {
                Log::error('Admin two-factor mail failed', ['template' => $template, 'error' => $e->getMessage()]);
            }
        })->afterResponse();
    }

    public function event(Admin|int $admin, string $event, ?Admin $actor = null, string $actorType = 'self', array $meta = []): void
    {
        AdminTwoFactorEvent::record($admin, $event, $actor, $actorType, $meta);
    }
}
