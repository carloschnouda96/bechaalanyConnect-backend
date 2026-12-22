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
        Cache::put($this->key($token), ['user_id' => $userId, 'via' => $via, 'ip' => $ip, 'attempts' => 0] + $extra, (int) config('services.two_factor.challenge_ttl', 600));

        return $token;
    }

    public function peek(?string $token): ?array
    {
        if (!is_string($token) || !str_starts_with($token, self::PREFIX)) {
            return null;
        }

        return Cache::get($this->key($token));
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
        Cache::put($this->key($token), $data, (int) config('services.two_factor.challenge_ttl', 600));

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
