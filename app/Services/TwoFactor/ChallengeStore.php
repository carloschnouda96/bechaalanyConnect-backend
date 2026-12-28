<?php

namespace App\Services\TwoFactor;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A pending sign-in: the first factor passed, the second not yet. Held in the cache behind an
 * opaque token (stored only as a hash), valid ten minutes, five code attempts, single use.
 * Cache lost = the owner signs in again (fails closed).
 */
class ChallengeStore
{
    public const PREFIX = 'tfc_';

    private function key(string $token): string
    {
        return '2fa:challenge:' . hash('sha256', $token);
    }

    public function open(int $userId, string $via, string $ip, array $extra = []): string
    {
        $token = self::PREFIX . Str::random(40);
        $ttl = (int) config('services.two_factor.challenge_ttl', 600);
        Cache::put($this->key($token), ['user_id' => $userId, 'via' => $via, 'ip' => $ip, 'attempts' => 0, 'expires_at' => now()->timestamp + $ttl] + $extra, $ttl);

        return $token;
    }

    public function lockName(string $token): string
    {
        return '2fa:challenge-attempt:' . hash('sha256', $token);
    }

    /**
     * Runs one code check at a time per challenge. Guesses sent together would otherwise all be
     * checked against the same attempt count. Throws LockTimeoutException when it cannot start.
     */
    public function oneAtATime(string $token, callable $check)
    {
        return Cache::lock($this->lockName($token), 15)->block((int) config('services.two_factor.challenge_lock_wait', 5), $check);
    }

    public function peek(?string $token): ?array
    {
        if (!is_string($token) || !str_starts_with($token, self::PREFIX)) {
            return null;
        }

        $data = Cache::get($this->key($token));

        // The life of a challenge is fixed when it opens; a wrong guess writes it back but never extends it.
        return is_array($data) && ($data['expires_at'] ?? PHP_INT_MAX) > now()->timestamp ? $data : null;
    }

    /** @return int attempts left; 0 means the challenge was deleted */
    public function recordFailure(string $token): int
    {
        $data = $this->peek($token);
        if (!$data) {
            return 0;
        }
        $data['attempts']++;
        $max = (int) config('services.two_factor.challenge_attempts', 5);
        if ($data['attempts'] >= $max) {
            Cache::forget($this->key($token));

            return 0;
        }
        $left = isset($data['expires_at'])
            ? max(1, $data['expires_at'] - now()->timestamp)
            : (int) config('services.two_factor.challenge_ttl', 600);
        Cache::put($this->key($token), $data, $left);

        return $max - $data['attempts'];
    }

    /** Single use: the first caller gets the context, any other gets null. */
    public function consume(string $token): ?array
    {
        $lock = Cache::lock('2fa:challenge-lock:' . hash('sha256', $token), 10);
        if (!$lock->get()) {
            return null;
        }
        try {
            $data = $this->peek($token);
            if ($data) {
                Cache::forget($this->key($token));
            }

            return $data;
        } finally {
            $lock->release();
        }
    }
}
