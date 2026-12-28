<?php

namespace App\Support;

use Laravel\Sanctum\Sanctum;

/**
 * What `sanctum:prune-expired` does, as a plain query. Sanctum registers that command only for
 * the console, so calling it from the HTTP cron threw "command does not exist": the hourly sync
 * answered 500 every time and expired storefront tokens were never removed.
 */
class ExpiredTokens
{
    /** Deletes tokens that expired more than $hours ago. Returns how many. */
    public static function prune(int $hours = 24): int
    {
        $model = Sanctum::$personalAccessTokenModel;
        $removed = 0;

        if ($expiration = (int) config('sanctum.expiration')) {
            $removed += $model::where('created_at', '<', now()->subMinutes($expiration + ($hours * 60)))->delete();
        }

        return $removed + $model::where('expires_at', '<', now()->subHours($hours))->delete();
    }
}
