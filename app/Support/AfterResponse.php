<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Runs work once the reply is on its way to the customer.
 *
 * A notification mail sent inside a checkout or top-up request makes the customer wait on
 * the mail server, and a slow one turns into "No response" on a request that had already
 * taken their money. Failures are logged: the record they describe is already saved.
 */
final class AfterResponse
{
    public static function run(callable $work, string $failureMessage, array $context = []): void
    {
        $done = false;

        app()->terminating(function () use ($work, $failureMessage, $context, &$done) {
            if ($done) {
                return; // a long-lived application instance runs these on every request
            }
            $done = true;

            try {
                $work();
            } catch (\Throwable $e) {
                Log::error($failureMessage, $context + ['exception' => $e]);
            }
        });
    }
}
