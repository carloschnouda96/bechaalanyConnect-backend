<?php

namespace App\Console\Commands;

use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lists products whose type is not the one their supplier's catalog asks for, and corrects
 * them with --fix after a confirmation. It reads supplier catalogs only, never an order.
 *
 * Only a change between player ID, code and phone is made here: those three sell whole units,
 * so no price moves. Coin and social types price per `unit_amount`, so a change to or from
 * them is listed for a person to do.
 */
class FixSupplierProductTypes extends Command
{
    private const UNIT_PRICED = [Product::TYPE_USER_ID, Product::TYPE_CODE, Product::TYPE_PHONE];

    private const LABELS = [
        Product::TYPE_USER_ID => 'User ID',
        Product::TYPE_CODE => 'Code (asks nothing)',
        Product::TYPE_PHONE => 'Phone number',
        Product::TYPE_COIN => 'Coins',
        Product::TYPE_SOCIAL => 'Social media',
    ];

    protected $signature = 'catalog:fix-types
        {--fix : Correct the listed products, after a confirmation}
        {--only= : Comma-separated product ids to look at}';

    protected $description = 'List (and with --fix correct) products whose type is not the one their supplier needs';

    public function handle(SupplierRegistry $registry): int
    {
        $needed = $this->neededTypes($registry);
        $only = array_filter(array_map('intval', explode(',', (string) $this->option('only'))));
        if (filled($this->option('only')) && $only === []) {
            $this->error('--only takes product ids, for example --only=745,4247');

            return self::INVALID;
        }

        $findings = [];
        $products = Product::withoutGlobalScope('cms_draft_flag')
            ->when($only, fn ($q) => $q->whereIn('id', $only))
            ->orderBy('id')->get()->keyBy('id');
        $rows = ProductsVariation::withoutGlobalScope('cms_draft_flag')->withoutEagerLoads()
            ->whereIn('product_id', $products->keys())
            ->get(['id', 'product_id', 'external_source', 'external_id'])->groupBy('product_id');

        foreach ($products as $product) {
            $finding = $this->inspect($product, $rows->get($product->id, collect()), $needed);
            if ($finding) {
                $findings[] = $finding;
            }
        }

        if ($findings === []) {
            $this->info('Every product that could be checked has the right type.');

            return self::SUCCESS;
        }

        $this->table(['id', 'product', 'supplier', 'now', 'needs', 'action'], array_map(fn ($f) => [
            $f['id'], $f['name'], $f['source'], self::LABELS[$f['from']] ?? $f['from'],
            implode(' + ', array_map(fn ($t) => self::LABELS[$t] ?? $t, $f['needs'])), $f['to'] ? 'fix' : 'by hand',
        ], $findings));

        $fixable = array_values(array_filter($findings, fn ($f) => $f['to'] !== null));
        $this->line(count($fixable) . ' can be fixed here, ' . (count($findings) - count($fixable)) . ' by hand.');

        if (!$this->option('fix')) {
            $this->line('Nothing was changed. Add --fix to correct them.');

            return self::SUCCESS;
        }

        if ($fixable === [] || !$this->confirm('Change the type of ' . count($fixable) . ' product(s)?', false)) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        return $this->apply($fixable);
    }

    /** @return array<string, array<string, int>> source => [external_id => product type] */
    private function neededTypes(SupplierRegistry $registry): array
    {
        $needed = [];
        foreach ($registry->enabled() as $connector) {
            $key = $connector->key();
            // The type never comes from the scraped page, which is tens of MB.
            config(["services.{$key}.scrape_details" => false]);

            try {
                foreach ($connector->fetchCatalog() as $dto) {
                    $needed[$key][(string) $dto->externalId] = (int) $dto->productTypeId;
                }
                $this->line("{$key}: " . count($needed[$key] ?? []) . ' items read.');
            } catch (\Throwable $e) {
                unset($needed[$key]);
                $this->warn("{$key}: catalog could not be read, so its products were not checked.");
                Log::warning('catalog:fix-types could not read a supplier catalog', ['source' => $key, 'error' => $e->getMessage()]);
            }
        }

        return $needed;
    }

    private function inspect(Product $product, $rows, array $needed): ?array
    {
        $types = [];
        $sources = [];
        $unknown = false;
        foreach ($rows as $row) {
            $source = $row->external_source ?: $product->external_source;
            $type = $source ? ($needed[$source][(string) $row->external_id] ?? null) : null;
            if ($type === null) {
                $unknown = true;
                continue;
            }
            $types[$type] = $type;
            $sources[$source] = $source;
        }

        $current = (int) $product->product_type_id;
        if (collect($types)->every(fn ($type) => SupplierCatalogSync::productAcceptsRow($current, $type))) {
            return null;
        }

        // An option we could not check (hand-made, or no longer in the catalog) may be why
        // staff chose this type, so a person decides.
        $to = count($types) === 1 && !$unknown ? reset($types) : null;
        if (!in_array($to, self::UNIT_PRICED, true) || !in_array($current, self::UNIT_PRICED, true)) {
            $to = null;
        }

        return [
            'id' => $product->id,
            'name' => mb_strimwidth((string) ($product->name ?: $product->slug), 0, 45, '…'),
            'source' => implode(', ', $sources),
            'from' => $current,
            'needs' => array_values($types),
            'to' => $to,
        ];
    }

    private function apply(array $fixable): int
    {
        $changed = 0;
        $sources = [];
        foreach ($fixable as $f) {
            // Only if staff have not changed it since the list was made.
            $done = Product::withoutGlobalScope('cms_draft_flag')->where('id', $f['id'])
                ->where('product_type_id', $f['from'])->update(['product_type_id' => $f['to']]);
            if ($done) {
                $changed++;
                $sources[$f['source']] = $f['source'];
                Log::info('catalog:fix-types changed a product type', ['product_id' => $f['id'], 'from' => $f['from'], 'to' => $f['to']]);
            }
        }

        $this->info("{$changed} product(s) changed. The old types are in storage/logs/laravel.log.");
        foreach (array_unique(explode(', ', implode(', ', $sources))) as $source) {
            if ($source !== '') {
                $this->line("Now run: php artisan {$source}:sync");
            }
        }

        return self::SUCCESS;
    }
}
