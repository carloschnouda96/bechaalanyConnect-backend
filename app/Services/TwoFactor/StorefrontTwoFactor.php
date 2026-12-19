<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use App\UserTwoFactor;
use Illuminate\Support\Facades\DB;

/** Setup, confirmation, recovery codes and removal of a customer's second factor. */
class StorefrontTwoFactor
{
    private const PENDING_MINUTES = 60;

    public function __construct(
        private Totp $totp,
        private RecoveryCodes $recovery,
        private QrCodeSvg $qr,
        private TwoFactorVerifier $verifier,
        private RememberedDevices $devices,
    ) {
    }

    public function devices(): RememberedDevices
    {
        return $this->devices;
    }

    public function isEnabled(User $user): bool
    {
        return UserTwoFactor::where('user_id', $user->id)->whereNotNull('confirmed_at')->exists();
    }

    public function find(User $user): ?UserTwoFactor
    {
        return UserTwoFactor::where('user_id', $user->id)->whereNotNull('confirmed_at')->first();
    }

    /** @return array{secret: string, otpauth_uri: string, qr: string} */
    public function beginSetup(User $user): array
    {
        $secret = $this->totp->generateSecret();
        // Replaces any unconfirmed attempt; a confirmed factor is never touched by a setup.
        UserTwoFactor::where('user_id', $user->id)->whereNull('confirmed_at')->delete();
        if ($this->isEnabled($user)) {
            abort(409, 'Two-factor is already enabled.');
        }
        UserTwoFactor::create(['user_id' => $user->id, 'secret' => $secret]);

        $uri = $this->totp->provisioningUri((string) config('services.two_factor.issuer'), $user->email, $secret);

        return ['secret' => $secret, 'otpauth_uri' => $uri, 'qr' => $this->qr->dataUri($uri)];
    }

    /** @return string[]|null the plaintext recovery codes (shown once), or null when the code is wrong or the setup expired */
    public function confirm(User $user, string $code): ?array
    {
        return DB::transaction(function () use ($user, $code) {
            $row = UserTwoFactor::where('user_id', $user->id)->whereNull('confirmed_at')->lockForUpdate()->first();
            if (!$row || $row->created_at->lt(now()->subMinutes(self::PENDING_MINUTES))) {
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
            ])->save();

            return $codes['plain'];
        });
    }

    /** @return string[] */
    public function regenerateCodes(User $user): array
    {
        $row = $this->find($user);
        $codes = $this->recovery->generate();
        $row->forceFill(['recovery_codes' => $codes['hashes'], 'recovery_codes_generated_at' => now()])->save();

        return $codes['plain'];
    }

    public function disable(User $user): void
    {
        UserTwoFactor::where('user_id', $user->id)->delete();
        $this->devices->forgetAll($user->id);
    }

    public function verify(User $user, string $input): VerificationResult
    {
        $row = $this->find($user);

        return $row ? $this->verifier->verify($row, $input) : VerificationResult::failed();
    }
}
