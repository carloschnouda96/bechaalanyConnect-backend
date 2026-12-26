<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When an order was last sent to its supplier. "Pending at the supplier for days" was counted
 * from the day the customer placed the order, so one that waited four days for approval was
 * listed as stuck the minute it was approved. Registered in cms_pages.fields because a CMS
 * page save drops any column missing from it. Orders sent before this have no value and are
 * still counted from their order date.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'supplier_sent_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('supplier_sent_at')->nullable();
            });
        }

        $page = DB::table('cms_pages')->where('route', 'orders')->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->fields, true) ?: [];
        if (!in_array('supplier_sent_at', array_column($fields, 'name'), true)) {
            $fields[] = [
                'name' => 'supplier_sent_at',
                'migration_type' => 'timestamp',
                'form_field' => 'text',
                'description' => 'When this order was last sent to its supplier. Read-only.',
                'hide_index' => 1,
                'hide_create' => 1,
                'hide_edit' => 1,
                'form_field_additionals_1' => null,
                'form_field_additionals_2' => null,
                'hide_show' => 0,
                'nullable' => '1',
                'unique' => '0',
            ];
            DB::table('cms_pages')->where('id', $page->id)->update(['fields' => json_encode($fields), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'supplier_sent_at')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('supplier_sent_at'));
        }

        $page = DB::table('cms_pages')->where('route', 'orders')->first();
        if ($page) {
            $fields = array_values(array_filter(json_decode($page->fields, true) ?: [], fn ($f) => $f['name'] !== 'supplier_sent_at'));
            DB::table('cms_pages')->where('id', $page->id)->update(['fields' => json_encode($fields)]);
        }
    }
};
