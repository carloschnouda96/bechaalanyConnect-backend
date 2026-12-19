<?php

namespace App\Services\TwoFactor;

use PragmaRX\Google2FA\Google2FA;

/** RFC 6238 TOTP, 6 digits, 30 s step, one step either side for clock skew. */
class Totp
{
    private const WINDOW = 1;

    private function engine(): Google2FA
    {
        return new Google2FA();
    }

    public function generateSecret(): string
    {
        return $this->engine()->generateSecretKey(32);
    }

    public function provisioningUri(string $issuer, string $account, string $secret): string
    {
        return $this->engine()->getQRCodeUrl($issuer, $account, $secret);
    }

    /**
     * @return int|null the matched timestep, or null. A timestep at or before $lastTimestep is a
     *                  replay of a code already used and is refused.
     */
    public function verifyAt(string $secret, string $code, ?int $lastTimestep): ?int
    {
        if (!preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        // The library returns `true` instead of the step when no old step is given, so always give one.
        $matched = $this->engine()->verifyKeyNewer($secret, $code, $lastTimestep ?? 0, self::WINDOW, $this->currentStep());

        return is_int($matched) ? $matched : null;
    }

    /** The code for a moment, for tests and the CMS setup check. */
    public function codeAt(string $secret): string
    {
        return $this->engine()->oathTotp($secret, $this->currentStep());
    }

    /** The current 30 s step, from the application clock (so tests can travel in time). */
    private function currentStep(): int
    {
        return intdiv(now()->timestamp, 30);
    }
}
