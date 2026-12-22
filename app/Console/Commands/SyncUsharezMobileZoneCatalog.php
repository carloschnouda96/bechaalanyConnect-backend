<?php

namespace App\Console\Commands;

use App\Services\Suppliers\Connectors\UsharezMobileZoneConnector;

/**
 *   php artisan usharez-mz:sync              # discover categories + sync products & prices
 *   php artisan usharez-mz:sync --categories # only refresh the supplier category list
 */
class SyncUsharezMobileZoneCatalog extends SyncSupplierCatalogCommand
{
    protected $signature = 'usharez-mz:sync {--categories : Only discover/refresh supplier categories}';

    protected $description = 'Sync the usharez Mobile Zone account catalog and prices into the local product tables';

    protected function supplierKey(): string
    {
        return UsharezMobileZoneConnector::KEY;
    }
}
