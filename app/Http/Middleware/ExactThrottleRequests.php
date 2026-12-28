<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;

/**
 * The framework's request limits, exact when requests arrive together.
 *
 * It reads each counter and then adds one, so requests that arrive together all read the same number
 * and all pass (23 of 20, 8 of 5). No cache store fixes that by itself. Here each counter is locked
 * from the read to the add and released before the request runs.
 *
 * Bound over ThrottleRequests in AppServiceProvider, so the `throttle` alias, the middleware order and
 * the tests that switch limits off keep naming the framework's class.
 */
class ExactThrottleRequests extends ThrottleRequests
{
    /** Longest wait for a counter. More requests than that at once are refused. */
    private const WAIT_SECONDS = 2;

    protected function handleRequest($request, Closure $next, array $limits)
    {
        $locks = [];
        $release = function () use (&$locks) {
            while ($lock = array_pop($locks)) {
                $lock->release();
            }
        };

        try {
            // Always in the same order, so two requests with the same two counters cannot block each other.
            foreach (collect($limits)->unique('key')->sortBy('key', SORT_STRING) as $limit) {
                $lock = Cache::lock('throttle:' . sha1($limit->key), 5)->betweenBlockedAttemptsSleepFor(5);

                try {
                    $lock->block(self::WAIT_SECONDS);
                } catch (LockTimeoutException) {
                    throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
                }

                $locks[] = $lock;
            }

            return parent::handleRequest($request, function ($request) use ($next, $release) {
                $release();

                return $next($request);
            }, $limits);
        } finally {
            $release();
        }
    }
}
