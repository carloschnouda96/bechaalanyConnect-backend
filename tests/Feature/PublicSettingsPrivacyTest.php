<?php

namespace Tests\Feature;

use App\FixedSetting;
use Tests\TestCase;

/**
 * GET /{locale}/general returns the settings row to anyone. Fields entered for the staff-only
 * sales report must not ride along (QA ACC-012).
 */
class PublicSettingsPrivacyTest extends TestCase
{
    public function test_report_and_company_fields_are_not_serialised(): void
    {
        $internal = [
            'report_lbp_per_usd' => 89500,
            'company_legal_name' => 'Example SARL',
            'company_legal_name_ar' => 'مثال',
            'company_address' => '1 Example Street',
            'company_address_ar' => 'شارع',
            'company_mof_number' => '123456',
            'company_vat_number' => '654321-601',
            'company_commercial_register' => '9999',
            'company_phone' => '01 000 000',
            'company_email' => 'accounts@example.test',
            'admin_email' => 'admin@example.test',
            'lbp_per_usd' => 89500,
        ];
        $settings = (new FixedSetting())->forceFill($internal + ['phone' => '03 000 000']);

        $public = $settings->toArray();

        $this->assertSame([], array_values(array_intersect(array_keys($internal), array_keys($public))));
        $this->assertSame('03 000 000', $public['phone'], 'storefront fields must still ship');
        // Staff pages read the attributes directly and are not affected.
        $this->assertSame('Example SARL', $settings->company_legal_name);
    }
}
