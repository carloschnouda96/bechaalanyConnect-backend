<?php

namespace App\Console\Commands;

use App\Services\Suppliers\Connectors\UsharezMobileZoneConnector;

/**
 * Polls pending usharez Mobile Zone quota jobs (same behaviour as usharez:check-orders).
 *   php artisan usharez-mz:check-orders
 */
class CheckUsharezMobileZoneOrders extends CheckSupplierOrdersCommand
{
    protected $signature = 'usharez-mz:check-orders {--limit=100 : Max orders to poll per run}';

    protected $description = 'Poll pending usharez Mobile Zone quota jobs and apply their outcome';

    protected function supplierKey(): string
    {
        return UsharezMobileZoneConnector::KEY;
    }
}
