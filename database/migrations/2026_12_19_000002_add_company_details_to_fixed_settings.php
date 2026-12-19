<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 07 — the company identity printed on the sales report, plus a separate ACCOUNTING LBP
 * rate. All nullable; the report simply omits an empty line. Which of these the Ministry of
 * Finance actually requires is to be confirmed with the client's accountant.
 *
 * report_lbp_per_usd is deliberately NOT the supplier-cost `lbp_per_usd`: changing it never
 * re-prices a catalog. Registered as `double` (the vendor's bare ->decimal() would narrow it to
 * (8,2)); SchemaManifest restores decimal(20,4).
 */
return new class extends Migration
{
    private const TEXT = [
        'company_legal_name' => 'Company legal name, printed on the sales report.',
        'company_legal_name_ar' => 'Company legal name in Arabic, printed on the sales report.',
        'company_address' => 'Company address, printed on the sales report.',
        'company_address_ar' => 'Company address in Arabic, printed on the sales report.',
        'company_mof_number' => 'Ministry of Finance / financial registration number, printed on the sales report (confirm the exact wording with your accountant).',
        'company_vat_number' => 'VAT number, printed on the sales report when filled.',
        'company_commercial_register' => 'Commercial register number, printed on the sales report.',
        'company_phone' => 'Company phone, printed on the sales report.',
        'company_email' => 'Company email, printed on the sales report.',
    ];

    public function up(): void
    {
        Schema::table('fixed_settings', function (Blueprint $table) {
            foreach (array_keys(self::TEXT) as $column) {
                if (!Schema::hasColumn('fixed_settings', $column)) {
                    $table->string($column, 191)->nullable();
                }
            }
            if (!Schema::hasColumn('fixed_settings', 'report_lbp_per_usd')) {
                $table->decimal('report_lbp_per_usd', 20, 4)->nullable();
            }
        });

        $defs = [];
        foreach (self::TEXT as $name => $description) {
            $defs[] = ['name' => $name, 'migration_type' => 'string', 'form_field' => 'text', 'description' => $description];
        }
        $defs[] = [
            'name' => 'report_lbp_per_usd', 'migration_type' => 'double', 'form_field' => 'number',
            'description' => 'Lebanese Pounds per 1 USD for the sales report\'s LBP columns (an accounting rate). Separate from the supplier price rate above: changing this never re-prices anything. Leave empty to hide the LBP columns.',
        ];

        $page = DB::table('cms_pages')->where('route', 'fixed-settings')->first();
        if (!$page) {
            return;
        }
        $fields = json_decode($page->fields ?? '[]', true) ?: [];
        $present = array_column($fields, 'name');
        foreach ($defs as $def) {
            if (!in_array($def['name'], $present, true)) {
                $fields[] = $def + [
                    'form_field_additionals_1' => null, 'form_field_additionals_2' => null,
                    'hide_index' => 1, 'hide_create' => 0, 'hide_edit' => 0, 'hide_show' => 0,
                    'nullable' => '1', 'unique' => '0',
                ];
            }
        }
        DB::table('cms_pages')->where('route', 'fixed-settings')->update(['fields' => json_encode($fields), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $names = array_merge(array_keys(self::TEXT), ['report_lbp_per_usd']);
        $page = DB::table('cms_pages')->where('route', 'fixed-settings')->first();
        if ($page) {
            $fields = array_values(array_filter(
                json_decode($page->fields ?? '[]', true) ?: [],
                fn ($f) => !in_array($f['name'] ?? null, $names, true)
            ));
            DB::table('cms_pages')->where('route', 'fixed-settings')->update(['fields' => json_encode($fields), 'updated_at' => now()]);
        }
        Schema::table('fixed_settings', function (Blueprint $table) use ($names) {
            foreach ($names as $column) {
                if (Schema::hasColumn('fixed_settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
