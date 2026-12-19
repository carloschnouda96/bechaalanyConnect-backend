<?php

namespace App\Console\Commands;

use App\Services\Suppliers\Connectors\TopupappConnector;

/**
 *   php artisan topupapp:sync              # discover categories + sync products & prices
 *   php artisan topupapp:sync --categories # only refresh the supplier category list
 */
class SyncTopupappCatalog extends SyncSupplierCatalogCommand
{
    protected $signature = 'topupapp:sync {--categories : Only discover/refresh supplier categories}';

    protected $description = 'Sync the Top Up (topupapp.net) catalog and prices into the local product tables';

    protected function supplierKey(): string
    {
        return TopupappConnector::KEY;
    }
}
