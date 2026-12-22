<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the checkout asks the customer for, and a record of what it asked.
 *
 * The product type used to be the only thing deciding the input (user id, phone, link).
 * "Every Swift product asks for a WhatsApp number" is a rule about a SUPPLIER, which a
 * product type cannot express, so:
 *
 *  - products_variations.input_fields: the inputs a supplier declares for that variation,
 *    rewritten on every sync (null = use the product-type default).
 *  - orders.recipient_inputs: a snapshot of what was asked and answered, so an order is
 *    displayed with the labels it was placed under.
 *  - fixed_settings_translations.whatsapp_number_label / _placeholder: the customer-facing
 *    wording, editable like the existing user id and phone labels.
 *
 * All three columns are registered in cms_pages (the json ones read-only), otherwise the
 * next CMS page-schema save drops them (CLAUDE.md "The CMS rewrites your schema").
 * json round-trips safely through the vendor's bare ->json()->nullable()->change().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products_variations', 'input_fields')) {
            Schema::table('products_variations', function (Blueprint $table) {
                $table->json('input_fields')->nullable()->after('external_details');
            });
        }

        if (!Schema::hasColumn('orders', 'recipient_inputs')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->json('recipient_inputs')->nullable()->after('recipient_phone_number');
            });
        }

        foreach (['whatsapp_number_label', 'whatsapp_number_placeholder'] as $column) {
            if (!Schema::hasColumn('fixed_settings_translations', $column)) {
                Schema::table('fixed_settings_translations', function (Blueprint $table) use ($column) {
                    $table->string($column, 191)->nullable();
                });
            }
        }

        $this->registerFields('products-variations', 'fields', [[
            'name' => 'input_fields',
            'migration_type' => 'json',
            'description' => 'Checkout inputs declared by the supplier (for example a WhatsApp number), rewritten on every sync. Read-only; empty means the product type decides.',
            'hide_show' => 0,
        ]]);

        $this->registerFields('orders', 'fields', [[
            'name' => 'recipient_inputs',
            'migration_type' => 'json',
            'description' => 'What the customer was asked for at checkout and what they answered. Read-only.',
            'hide_show' => 0,
        ]]);

        $this->registerFields('fixed-settings', 'translatable_fields', [
            ['name' => 'whatsapp_number_label', 'migration_type' => 'string', 'form_field' => 'text', 'description' => null, 'hide_index' => 1, 'hide_create' => 0, 'hide_edit' => 0, 'hide_show' => 0],
            ['name' => 'whatsapp_number_placeholder', 'migration_type' => 'string', 'form_field' => 'text', 'description' => null, 'hide_index' => 1, 'hide_create' => 0, 'hide_edit' => 0, 'hide_show' => 0],
        ]);

        $this->seedLabels();
    }

    public function down(): void
    {
        $this->unregisterFields('products-variations', 'fields', ['input_fields']);
        $this->unregisterFields('orders', 'fields', ['recipient_inputs']);
        $this->unregisterFields('fixed-settings', 'translatable_fields', ['whatsapp_number_label', 'whatsapp_number_placeholder']);

        if (Schema::hasColumn('products_variations', 'input_fields')) {
            Schema::table('products_variations', fn (Blueprint $table) => $table->dropColumn('input_fields'));
        }
        if (Schema::hasColumn('orders', 'recipient_inputs')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('recipient_inputs'));
        }
        foreach (['whatsapp_number_label', 'whatsapp_number_placeholder'] as $column) {
            if (Schema::hasColumn('fixed_settings_translations', $column)) {
                Schema::table('fixed_settings_translations', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    /**
     * @param array<int,array<string,mixed>> $definitions
     */
    private function registerFields(string $route, string $column, array $definitions): void
    {
        $page = DB::table('cms_pages')->where('route', $route)->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->{$column} ?? '[]', true) ?: [];
        $present = array_column($fields, 'name');

        foreach ($definitions as $definition) {
            if (in_array($definition['name'], $present, true)) {
                continue;
            }

            $fields[] = $definition + [
                'form_field' => 'textarea',
                'form_field_additionals_1' => null,
                'form_field_additionals_2' => null,
                'hide_index' => 1,
                'hide_create' => 1,
                'hide_edit' => 1,
                'nullable' => '1',
                'unique' => '0',
            ];
        }

        DB::table('cms_pages')->where('route', $route)->update([
            $column => json_encode($fields),
            'updated_at' => now(),
        ]);
    }

    /** @param string[] $names */
    private function unregisterFields(string $route, string $column, array $names): void
    {
        $page = DB::table('cms_pages')->where('route', $route)->first();
        if (!$page) {
            return;
        }

        $fields = array_values(array_filter(
            json_decode($page->{$column} ?? '[]', true) ?: [],
            fn ($field) => !in_array($field['name'] ?? null, $names, true)
        ));

        DB::table('cms_pages')->where('route', $route)->update([$column => json_encode($fields), 'updated_at' => now()]);
    }

    /** Only fills a label that is still empty, so an admin's wording is never overwritten. */
    private function seedLabels(): void
    {
        $defaults = [
            'en' => ['whatsapp_number_label' => 'WhatsApp Number *', 'whatsapp_number_placeholder' => '+961 3 123 456'],
            'ar' => ['whatsapp_number_label' => 'رقم واتساب *', 'whatsapp_number_placeholder' => '+961 3 123 456'],
        ];

        foreach ($defaults as $locale => $values) {
            foreach ($values as $column => $value) {
                DB::table('fixed_settings_translations')
                    ->where('locale', $locale)
                    ->whereNull($column)
                    ->update([$column => $value]);
            }
        }
    }
};
