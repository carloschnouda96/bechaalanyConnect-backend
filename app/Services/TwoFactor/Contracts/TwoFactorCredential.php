<?php

namespace App\Services\TwoFactor\Contracts;

/**
 * What the verifier needs from a stored second factor, so the algorithm layer owns no table.
 * The storefront (user_two_factor) and the CMS (admin_two_factor) each implement it on their own model.
 */
interface TwoFactorCredential
{
    /** The TOTP secret, or null when it cannot be read (e.g. APP_KEY rotated): recovery codes still work. */
    public function secret(): ?string;

    public function isConfirmed(): bool;

    /** @return string[] sha256 hashes of the unused recovery codes */
    public function recoveryHashes(): array;

    public function lastTimestep(): ?int;

    public function recordTimestep(int $timestep): void;

    /** @param string[] $hashes */
    public function replaceRecoveryHashes(array $hashes): void;

    public function replaceSecret(string $secret): void;
}
