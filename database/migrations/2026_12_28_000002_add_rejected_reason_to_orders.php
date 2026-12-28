<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Why staff rejected an order, as credits_transfer.rejected_reason already does for top-ups.
 * Optional, typed on the order form or in the bulk bar, and shown to the customer while the
 * order is rejected (Order::toArray()).
 *
 * Registered in cms_pages, otherwise the next page-schema save drops the column.
 */
return new class extends Migration
{
    private const FIELD = 'rejected_reason';

    public function up(): void
    {
        if (!Schema::hasColumn('orders', self::FIELD)) {
            Schema::table('orders', function (Blueprint $table) {
                $table->longText(self::FIELD)->nullable()->after('statuses_id');
            });
        }

        $this->saveFields(function (array $fields) {
            if (in_array(self::FIELD, array_column($fields, 'name'), true)) {
                return $fields;
            }

            $field = [
                'name' => self::FIELD,
                'migration_type' => 'longText',
                'form_field' => 'textarea',
                'form_field_additionals_1' => null,
                'form_field_additionals_2' => null,
                'description' => 'Optional. The customer sees this on the order page and in the rejection email. Used only when the order is rejected.',
                'hide_index' => 1,
                'hide_create' => 1,
                'hide_edit' => 0,
                'hide_show' => 0,
                'nullable' => '1',
                'unique' => '0',
            ];

            // Beside the status it explains.
            $at = array_search('statuses_id', array_column($fields, 'name'), true);
            array_splice($fields, $at === false ? count($fields) : $at + 1, 0, [$field]);

            return $fields;
        });
    }

    public function down(): void
    {
        $this->saveFields(fn (array $fields) => array_values(array_filter(
            $fields,
            fn ($field) => ($field['name'] ?? null) !== self::FIELD
        )));

        if (Schema::hasColumn('orders', self::FIELD)) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(self::FIELD));
        }
    }

    private function saveFields(callable $change): void
    {
        $page = DB::table('cms_pages')->where('route', 'orders')->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->fields ?? '[]', true) ?: [];

        DB::table('cms_pages')->where('route', 'orders')->update([
            'fields' => json_encode($change($fields)),
            'updated_at' => now(),
        ]);
    }
};
