<?php

namespace App\Services\TwoFactor;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** "Remember this device": an opaque token, stored only as sha256, bound to one owner. */
class RememberedDevices
{
    public function __construct(private string $table = 'user_two_factor_devices', private string $ownerColumn = 'user_id')
    {
    }

    /** @return string the plaintext token, shown once (set it in an httpOnly cookie) */
    public function issue(int $ownerId, ?string $userAgent, int $days): string
    {
        $token = Str::random(48);
        DB::table($this->table)->insert([
            $this->ownerColumn => $ownerId,
            'token_hash' => hash('sha256', $token),
            'user_agent' => mb_substr((string) $userAgent, 0, 191),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
            'created_at' => now(),
        ]);

        return $token;
    }

    public function isValid(int $ownerId, ?string $token): bool
    {
        if (!is_string($token) || strlen($token) !== 48) {
            return false;
        }
        $query = DB::table($this->table)
            ->where($this->ownerColumn, $ownerId)
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now());

        if (!$query->exists()) {
            return false;
        }
        $query->update(['last_used_at' => now()]);

        return true;
    }

    public function count(int $ownerId): int
    {
        return DB::table($this->table)->where($this->ownerColumn, $ownerId)->where('expires_at', '>', now())->count();
    }

    public function forgetAll(int $ownerId): void
    {
        DB::table($this->table)->where($this->ownerColumn, $ownerId)->delete();
    }

    public function pruneExpired(): int
    {
        return DB::table($this->table)->where('expires_at', '<', now())->delete();
    }
}
