<?php

namespace App\Services\Suppliers\Connectors;

use App\Services\Usharez\UsharezClient;

/**
 * The second usharez account (Mobile Zone), linked to the primary one (Chadi 8iya).
 *
 * Same API, its own token: this is UsharezConnector under another key, exactly as Allo Sharejle
 * is YassenConnector. Everything downstream is already per key (sync lock, categories, matching,
 * withdrawal, polling, balance, cron), so the two accounts cannot touch each other's rows or
 * orders. The order is placed on the account whose variation the customer bought: there is no
 * routing or fallback between accounts.
 *
 * Ships disabled and unconfigured (no default URL or token).
 */
class UsharezMobileZoneConnector extends UsharezConnector
{
    public const KEY = 'usharez-mz';

    public function __construct(?float $lbpPerUsdOverride = null)
    {
        // The string casts are load-bearing: UsharezClient falls back to the PRIMARY account's
        // URL and token on null, so a missing value here would buy on Chadi 8iya's account.
        parent::__construct(
            new UsharezClient(
                (string) config('services.' . self::KEY . '.base_url'),
                (string) config('services.' . self::KEY . '.token'),
            ),
            $lbpPerUsdOverride,
        );
    }
}
