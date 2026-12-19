<?php

namespace App\Console\Commands;

use App\Services\Suppliers\Connectors\TopupappConnector;
use App\Services\Suppliers\LowBalanceAlert;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierRegistry;

/**
 * Polls pending Top Up orders (always asynchronous) and applies the outcome, then checks the wallet.
 *   php artisan topupapp:check-orders
 */
class CheckTopupappOrders extends CheckSupplierOrdersCommand
{
    protected $signature = 'topupapp:check-orders {--limit=50 : Max orders to poll per run}';

    protected $description = 'Poll pending Top Up orders and apply their outcome';

    protected function supplierKey(): string
    {
        return TopupappConnector::KEY;
    }

    public function handle(SupplierRegistry $registry, SupplierOrderFulfillment $fulfillment): int
    {
        $code = parent::handle($registry, $fulfillment);

        $connector = $registry->get(TopupappConnector::KEY);
        if ($connector && $connector->isEnabled() && $connector->isConfigured()) {
            LowBalanceAlert::check($connector);
        }

        return $code;
    }
}
