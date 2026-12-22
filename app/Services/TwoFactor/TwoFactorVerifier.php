<?php

namespace App\Services\TwoFactor;

use App\Services\TwoFactor\Contracts\TwoFactorCredential;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Checks an authenticator code or a recovery code against a stored credential. The row is
 * re-read under a lock inside a transaction, so two concurrent submissions of the same code
 * (or the same recovery code) cannot both succeed.
 */
class TwoFactorVerifier
{
    public function __construct(private Totp $totp, private RecoveryCodes $recovery)
    {
    }

    /** @param Model&TwoFactorCredential $credential */
    public function verify(Model $credential, string $input): VerificationResult
    {
        return DB::transaction(function () use ($credential, $input) {
            /** @var Model&TwoFactorCredential|null $row */
            $row = $credential->newQuery()->whereKey($credential->getKey())->lockForUpdate()->first();
            if (!$row || !$row->isConfirmed()) {
                return VerificationResult::failed();
            }

            $input = trim($input);

            if (preg_match('/^\d{6}$/', $input)) {
                $secret = $this->readSecret($row);
                $step = $secret === null ? null : $this->totp->verifyAt($secret, $input, $row->lastTimestep());
                if ($step !== null) {
                    $row->recordTimestep($step);

                    return new VerificationResult(true, VerificationResult::TOTP, count($row->recoveryHashes()));
                }

                return VerificationResult::failed();
            }

            if ($this->recovery->looksLikeRecoveryCode($input)) {
                $hashes = $row->recoveryHashes();
                $match = $this->recovery->match($input, $hashes);
                if ($match !== null) {
                    $left = array_values(array_diff($hashes, [$match]));
                    $row->replaceRecoveryHashes($left);

                    return new VerificationResult(true, VerificationResult::RECOVERY, count($left));
                }
            }

            return VerificationResult::failed();
        });
    }

    /**
     * Setting up a replacement device: the code must be valid for the NEW secret. The old
     * secret is replaced and the recovery codes are kept.
     *
     * @param Model&TwoFactorCredential $credential
     */
    public function confirmReplacement(Model $credential, string $newSecret, string $code): bool
    {
        return DB::transaction(function () use ($credential, $newSecret, $code) {
            $row = $credential->newQuery()->whereKey($credential->getKey())->lockForUpdate()->first();
            if (!$row || $this->totp->verifyAt($newSecret, trim($code), null) === null) {
                return false;
            }
            $row->replaceSecret($newSecret);

            return true;
        });
    }

    private function readSecret(TwoFactorCredential $row): ?string
    {
        try {
            return $row->secret();
        } catch (DecryptException $e) {
            // APP_KEY changed without APP_PREVIOUS_KEYS. Never silently drop 2FA: recovery codes still work.
            Log::critical('A two-factor secret cannot be decrypted; only recovery codes will work for it');

            return null;
        }
    }
}
