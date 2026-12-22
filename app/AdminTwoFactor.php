<?php

namespace App;

use App\Services\TwoFactor\Contracts\TwoFactorCredential;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's second factor. App-owned table (`admin_two_factor`), not a CMS model. Every change
 * that should end the admin's other sessions bumps `session_epoch`, which feeds the session stamp.
 */
class AdminTwoFactor extends Model implements TwoFactorCredential
{
    protected $table = 'admin_two_factor';
    protected $primaryKey = 'admin_id';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['secret', 'recovery_codes'];
    protected $casts = [
        'secret' => 'encrypted',
        'recovery_codes' => 'encrypted:array',
        'confirmed_at' => 'datetime',
        'recovery_codes_generated_at' => 'datetime',
        'last_used_timestep' => 'integer',
    ];

    public function secret(): ?string
    {
        return $this->secret;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function recoveryHashes(): array
    {
        return (array) ($this->recovery_codes ?? []);
    }

    public function lastTimestep(): ?int
    {
        return $this->last_used_timestep;
    }

    public function recordTimestep(int $timestep): void
    {
        // Using a code does not end other sessions.
        $this->forceFill(['last_used_timestep' => $timestep])->save();
    }

    public function replaceRecoveryHashes(array $hashes): void
    {
        $this->forceFill(['recovery_codes' => array_values($hashes), 'session_epoch' => $this->session_epoch + 1])->save();
    }

    public function replaceSecret(string $secret): void
    {
        $this->forceFill(['secret' => $secret, 'last_used_timestep' => null, 'session_epoch' => $this->session_epoch + 1])->save();
    }
}
