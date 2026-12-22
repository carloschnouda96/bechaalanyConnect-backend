<?php

namespace App\Services\TwoFactor;

class VerificationResult
{
    public const TOTP = 'totp';
    public const RECOVERY = 'recovery';

    public function __construct(
        public readonly bool $ok,
        public readonly ?string $method = null,
        public readonly int $recoveryCodesLeft = 0,
    ) {
    }

    public static function failed(): self
    {
        return new self(false);
    }
}
