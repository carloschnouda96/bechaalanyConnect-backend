<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 07 — cost snapshot on the order, so a period report can state cost and profit for orders
 * that were placed months ago. Until now every profit figure joined the variation's CURRENT cost,
 * which every supplier sync rewrites.
 *
 *  cost_total  DECIMAL(16,6)  the whole order's cost in USD (qty × per-unit cost), unrounded
 *  cost_source VARCHAR(16)    'placement' (captured at order time) | 'estimated' (backfilled from
 *                             the variation's cost today) | NULL (no cost known)
 *
 * Both columns are registered in cms_pages (read-only) in this same migration: an unregistered
 * column is dropped by the next CMS page-schema save. cost_total is registered as `double`, not
 * `decimal`, because the vendor's bare ->decimal() would narrow it to (8,2); SchemaManifest
 * restores the real width afterwards. No money moves: total_price, statuses and the ledger are
 * not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'cost_total')) {
                $table->decimal('cost_total', 16, 6)->nullable()->after('total_price');
            }
            if (!Schema::hasColumn('orders', 'cost_source')) {
                $table->string('cost_source', 16)->nullable()->after('cost_total');
            }
        });

        $hasIndex = collect(DB::select("SHOW INDEX FROM orders WHERE Key_name = 'orders_created_at_index'"))->isNotEmpty();
        if (!$hasIndex) {
            Schema::table('orders', fn (Blueprint $table) => $table->index('created_at', 'orders_created_at_index'));
        }

        // Backfill: an ESTIMATE from today's cost. Raw SQL so soft-deleted orders are included.
        DB::statement(
            "UPDATE orders o JOIN products_variations pv ON pv.id = o.product_variation_id
             SET o.cost_total = ROUND(COALESCE(pv.cost_price, pv.external_price) * COALESCE(o.quantity, 1), 6),
                 o.cost_source = 'estimated'
             WHERE o.cost_total IS NULL AND COALESCE(pv.cost_price, pv.external_price) IS NOT NULL"
        );

        $this->register('orders', [
            ['name' => 'cost_total', 'migration_type' => 'double', 'form_field' => 'number'],
            ['name' => 'cost_source', 'migration_type' => 'string', 'form_field' => 'text'],
        ]);
    }

    public function down(): void
    {
        $this->unregister('orders', ['cost_total', 'cost_source']);

        Schema::table('orders', function (Blueprint $table) {
            if (collect(DB::select("SHOW INDEX FROM orders WHERE Key_name = 'orders_created_at_index'"))->isNotEmpty()) {
                $table->dropIndex('orders_created_at_index');
            }
            foreach (['cost_source', 'cost_total'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function register(string $route, array $definitions): void
    {
        $page = DB::table('cms_pages')->where('route', $route)->first();
        if (!$page) {
            return;
        }
        $fields = json_decode($page->fields ?? '[]', true) ?: [];
        $present = array_column($fields, 'name');
        foreach ($definitions as $definition) {
            if (in_array($definition['name'], $present, true)) {
                continue;
            }
            $fields[] = $definition + [
                'form_field_additionals_1' => null,
                'form_field_additionals_2' => null,
                'hide_index' => 1,
                'hide_create' => 1,
                'hide_edit' => 1,
                'hide_show' => 0,
                'nullable' => '1',
                'unique' => '0',
            ];
        }
        DB::table('cms_pages')->where('route', $route)->update(['fields' => json_encode($fields), 'updated_at' => now()]);
    }

    private function unregister(string $route, array $names): void
    {
        $page = DB::table('cms_pages')->where('route', $route)->first();
        if (!$page) {
            return;
        }
        $fields = array_values(array_filter(
            json_decode($page->fields ?? '[]', true) ?: [],
            fn ($f) => !in_array($f['name'] ?? null, $names, true)
        ));
        DB::table('cms_pages')->where('route', $route)->update(['fields' => json_encode($fields), 'updated_at' => now()]);
    }
};
