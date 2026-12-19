<?php

namespace App\Services\Suppliers;

use App\Services\Suppliers\Contracts\HasCreditLine;
use App\Services\Suppliers\Contracts\SupplierConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A supplier wallet running low means orders stop being placed. Logs a critical (at most once
 * an hour) when balance + credit line falls under `services.{key}.low_balance_usd`; no threshold
 * means off. Shares the Supplier health balance cache, so the API is called at most every 5 minutes.
 */
class LowBalanceAlert
{
    public static function threshold(string $key): ?float
    {
        $value = config("services.{$key}.low_balance_usd");

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    public static function check(SupplierConnector $connector): bool
    {
        $threshold = self::threshold($connector->key());
        if ($threshold === null) {
            return false;
        }

        $balance = Cache::remember(
            'cms:supplier-balance:' . $connector->key(),
            300,
            fn () => rescue(fn () => $connector->balance(), null, false)
        );
        if ($balance === null) {
            return false;
        }

        $line = $connector instanceof HasCreditLine ? (float) ($connector->creditLine() ?? 0) : 0.0;
        $effective = (float) $balance + $line;

        if ($effective >= $threshold) {
            return false;
        }

        if (Cache::add('supplier-low-balance:' . $connector->key(), 1, 3600)) {
            Log::critical('Supplier wallet below threshold', [
                'source' => $connector->key(), 'balance' => $balance, 'credit_line' => $line, 'threshold' => $threshold,
            ]);
        }

        return true;
    }
}
