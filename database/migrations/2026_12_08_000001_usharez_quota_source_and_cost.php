<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * usharez's quota stock now reports, per row, `source` (supplier / own) and
     * `cost` (usharez's own cost, LBP). They are kept on the variation in
     * `products_variations.supplier_offer` (json), alongside every row the feed
     * listed for that size.
     *
     * Not in `external_details`: that column ships on the public product payload,
     * and this one holds cost data. `supplier_offer` is in ProductsVariation's
     * $extraHidden. Sync-owned and read-only; registered on the CMS page, or the
     * next page save drops it.
     */
    private const PAGE_ROUTE = 'products-variations';

    public function up(): void
    {
        if (!Schema::hasColumn('products_variations', 'supplier_offer')) {
            Schema::table('products_variations', function (Blueprint $table) {
                $table->json('supplier_offer')->nullable()->after('external_details');
            });
        }

        $page = DB::table('cms_pages')->where('route', self::PAGE_ROUTE)->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->fields, true) ?: [];
        if (in_array('supplier_offer', array_column($fields, 'name'), true)) {
            return;
        }

        $fields[] = [
            'name' => 'supplier_offer',
            'migration_type' => 'json',
            'form_field' => 'textarea',
            'form_field_additionals_1' => null,
            'form_field_additionals_2' => null,
            'description' => 'What the supplier currently offers for this row (source, supplier price and cost), read on every sync. Staff only, never shown to customers. Read-only.',
            'hide_index' => 1,
            'hide_create' => 1,
            'hide_edit' => 1,
            'hide_show' => 0,
            'nullable' => '1',
            'unique' => '0',
        ];

        DB::table('cms_pages')->where('route', self::PAGE_ROUTE)->update([
            'fields' => json_encode($fields),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $page = DB::table('cms_pages')->where('route', self::PAGE_ROUTE)->first();
        if ($page) {
            $fields = json_decode($page->fields, true) ?: [];
            $fields = array_values(array_filter($fields, fn ($f) => $f['name'] !== 'supplier_offer'));
            DB::table('cms_pages')->where('route', self::PAGE_ROUTE)->update([
                'fields' => json_encode($fields),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasColumn('products_variations', 'supplier_offer')) {
            Schema::table('products_variations', function (Blueprint $table) {
                $table->dropColumn('supplier_offer');
            });
        }
    }
};
