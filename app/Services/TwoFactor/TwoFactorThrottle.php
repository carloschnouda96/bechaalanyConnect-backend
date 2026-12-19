<?php

namespace App\Services\TwoFactor;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Second-factor failure limits that never refuse an owner on a count strangers can spend.
 *
 * - Per owner AND source: a hard refusal after 10 failures in 15 minutes. Only someone who already
 *   holds the first factor, at that source, can spend it.
 * - Across sources: a signal only (a critical log and one callback per 6 h). It never refuses.
 */
class TwoFactorThrottle
{
    public const PER_SOURCE = 10;
    public const SIGNAL_PER_HOUR = 30;

    public function tooMany(string $owner, string $source): bool
    {
        return RateLimiter::tooManyAttempts($this->sourceKey($owner, $source), self::PER_SOURCE);
    }

    /** @param callable|null $onSignal called once per 6 h when many sources are failing */
    public function recordFailure(string $owner, string $source, ?callable $onSignal = null): void
    {
        RateLimiter::hit($this->sourceKey($owner, $source), 900);

        $count = RateLimiter::hit('2fa:signal:' . sha1($owner), 3600);
        if ($count >= self::SIGNAL_PER_HOUR && Cache::add('2fa:signal-sent:' . sha1($owner), 1, 6 * 3600)) {
            Log::critical('Many failed two-factor codes on one account from many sources', ['owner_hash' => sha1($owner)]);
            if ($onSignal) {
                $onSignal();
            }
        }
    }

    public function clear(string $owner, string $source): void
    {
        RateLimiter::clear($this->sourceKey($owner, $source));
    }

    private function sourceKey(string $owner, string $source): string
    {
        return '2fa:fail:' . sha1($owner . '|' . $source);
    }
}
