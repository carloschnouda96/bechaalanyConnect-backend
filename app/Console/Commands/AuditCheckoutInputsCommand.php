<?php

namespace App\Console\Commands;

use App\Product;
use App\ProductsVariation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reports products whose type breaks the storefront's rule for what checkout asks for:
 * telecom recharge → phone number, gaming recharge → player ID, Swift → WhatsApp number.
 *
 * Which categories are "telecom" and "gaming" is not recorded anywhere, and category ids
 * differ per database, so they are passed in. Read-only unless --fix=telecom, which retypes
 * only MANUAL products (no supplier-sourced variation) from Direct Recharge to the phone
 * type. A supplier-sourced row is reported and never touched: the sync owns it.
 */
class AuditCheckoutInputsCommand extends Command
{
    protected $signature = 'catalog:audit-inputs
        {--telecom= : Comma-separated category ids that are telecom recharge}
        {--gaming= : Comma-separated category ids that are gaming recharge}
        {--fix= : "telecom" retypes manual Direct Recharge products in telecom categories to phone}
        {--phones : List phone-product orders whose stored number is not a Lebanese mobile}
        {--json : Print the report as JSON}';

    protected $description = 'Report (and optionally fix) products whose type does not match what checkout should ask for';

    public function handle(): int
    {
        $telecom = $this->ids('telecom');
        $gaming = $this->ids('gaming');
        $findings = [];

        if ($telecom) {
            foreach ($this->products($telecom) as $product) {
                $type = (int) $product->product_type_id;
                if ($type === Product::TYPE_PHONE) {
                    continue;
                }

                $supplier = $this->hasSupplierVariation($product);
                $fixable = $type === Product::TYPE_USER_ID && !$supplier && $product->external_source === null;
                $findings[] = [
                    'rule' => 'telecom → phone',
                    'product_id' => $product->id,
                    'type' => $type,
                    'source' => $product->external_source ?? ($supplier ? 'supplier variations' : 'manual'),
                    'action' => $fixable ? 'retype to phone' : 'REVIEW (not auto-fixable)',
                    'fixable' => $fixable,
                ];
            }
        }

        if ($gaming) {
            foreach ($this->products($gaming) as $product) {
                $type = (int) $product->product_type_id;
                if (in_array($type, [Product::TYPE_USER_ID, Product::TYPE_COIN], true)) {
                    continue;
                }

                $findings[] = [
                    'rule' => 'gaming → player id',
                    'product_id' => $product->id,
                    'type' => $type,
                    'source' => $product->external_source ?? 'manual',
                    'action' => $type === Product::TYPE_CODE ? 'REVIEW (code voucher: exempt?)' : 'REVIEW',
                    'fixable' => false,
                ];
            }
        }

        if ($this->option('phones')) {
            $orders = \App\Order::withTrashed()
                ->whereNotNull('recipient_phone_number')
                ->get(['id', 'recipient_phone_number', 'statuses_id']);

            foreach ($orders as $order) {
                if (!\App\Support\PhoneNumber::isLebaneseMobile($order->recipient_phone_number)) {
                    $findings[] = [
                        'rule' => 'stored phone is not a Lebanese mobile',
                        'product_id' => null,
                        'type' => null,
                        'source' => "order #{$order->id} ({$order->recipient_phone_number})",
                        'action' => 'REVIEW (read-only; connectors still accept it)',
                        'fixable' => false,
                    ];
                }
            }
        }

        $swiftOutsideRule = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', 'swift')
            ->whereNull('input_fields')
            ->count();
        if ($swiftOutsideRule > 0) {
            $findings[] = [
                'rule' => 'swift → whatsapp',
                'product_id' => null,
                'type' => null,
                'source' => 'swift',
                'action' => "{$swiftOutsideRule} Swift variation(s) have no declared input yet: run swift:sync",
                'fixable' => false,
            ];
        }

        if ($this->option('fix') === 'telecom') {
            foreach ($findings as $finding) {
                if (!$finding['fixable']) {
                    continue;
                }
                Product::withoutGlobalScope('cms_draft_flag')->where('id', $finding['product_id'])
                    ->update(['product_type_id' => Product::TYPE_PHONE]);
                Log::info('catalog:audit-inputs retyped a manual telecom product to phone.', ['product_id' => $finding['product_id']]);
                $this->line("Retyped product #{$finding['product_id']} to phone.");
            }
        } elseif ($this->option('fix') !== null && $this->option('fix') !== '') {
            $this->error('--fix only accepts "telecom".');

            return self::INVALID;
        }

        if ($this->option('json')) {
            $this->line(json_encode($findings, JSON_PRETTY_PRINT));
        } elseif ($findings === []) {
            $this->info('Nothing to report.');
        } else {
            $this->table(['rule', 'product', 'type', 'source', 'action'], array_map(
                fn ($f) => [$f['rule'], $f['product_id'], $f['type'], $f['source'], $f['action']],
                $findings
            ));
        }

        return self::SUCCESS;
    }

    /** @return int[] */
    private function ids(string $option): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $this->option($option)))));
    }

    private function products(array $categoryIds)
    {
        return Product::withoutGlobalScope('cms_draft_flag')
            ->whereHas('subcategory', fn ($q) => $q->withoutGlobalScope('cms_draft_flag')->whereIn('category_id', $categoryIds))
            ->get();
    }

    private function hasSupplierVariation(Product $product): bool
    {
        return ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('product_id', $product->id)
            ->where(fn ($q) => $q->whereNotNull('external_source')->orWhereNotNull('external_id'))
            ->exists();
    }
}
