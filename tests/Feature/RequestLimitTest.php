<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The framework reads a counter and then adds one, so requests that arrived together all read the
 * same number. `checks/limit-race.py` proves it with real parallel requests; here the second request
 * is started between the two steps of the first.
 */
class RequestLimitTest extends TestCase
{
    public int $ran = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(RateLimiter::class)->for('one-only', fn () => [
            Limit::perMinute(1)->by('minute'),
            Limit::perHour(3)->by('hour'),
        ]);
        Route::middleware('throttle:one-only')->get('/api/limit-probe', function () {
            $this->ran++;

            return 'ran';
        });
    }

    public function test_a_request_that_arrives_during_the_check_is_not_let_through(): void
    {
        $limiter = new class($this->app->make('cache')->store()) extends RateLimiter {
            public ?\Closure $between = null;

            public function hit($key, $decaySeconds = 60)
            {
                if ($run = $this->between) {
                    $this->between = null;
                    $run();
                }

                return parent::hit($key, $decaySeconds);
            }
        };
        $limiter->for('one-only', fn () => Limit::perMinute(1)->by('race'));
        $this->app->instance(RateLimiter::class, $limiter);

        $second = null;
        $limiter->between = function () use (&$second) {
            $second = $this->getJson('/api/limit-probe')->status();
        };

        $this->getJson('/api/limit-probe')->assertOk();
        $this->assertSame(429, $second);
        $this->assertSame(1, $this->ran);
    }

    public function test_the_limit_and_its_headers_are_unchanged(): void
    {
        $this->getJson('/api/limit-probe')->assertOk()->assertHeader('X-RateLimit-Limit', 1)->assertHeader('X-RateLimit-Remaining', 0);
        $this->getJson('/api/limit-probe')->assertStatus(429);

        // A refused request does not use up the hourly limit.
        $this->travel(61)->seconds();
        $this->getJson('/api/limit-probe')->assertOk();
        $this->travel(61)->seconds();
        $this->getJson('/api/limit-probe')->assertOk();
        $this->travel(61)->seconds();
        $this->getJson('/api/limit-probe')->assertStatus(429);
        $this->assertSame(3, $this->ran);
    }
}
