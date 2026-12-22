<?php

namespace Tests\Feature\Orders;

use App\Product;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

class AuditCheckoutInputsCommandTest extends TestCase
{
    use CreatesCatalog;

    public function test_it_reports_by_default_and_fixes_only_manual_telecom_products_on_request(): void
    {
        $manual = $this->createVariation(1.0, Product::TYPE_USER_ID)->product;
        $supplier = $this->createVariation(1.0, Product::TYPE_USER_ID, true, Product::SUPPLIER_AVAILABLE)->product;
        $category = $manual->subcategory->category_id;
        $supplierCategory = $supplier->subcategory->category_id;

        $this->artisan('catalog:audit-inputs', ['--telecom' => "$category,$supplierCategory"])->assertExitCode(0);
        $this->assertSame(Product::TYPE_USER_ID, $manual->fresh()->product_type_id, 'report only by default');

        $this->artisan('catalog:audit-inputs', ['--telecom' => "$category,$supplierCategory", '--fix' => 'telecom'])->assertExitCode(0);
        $this->assertSame(Product::TYPE_PHONE, $manual->fresh()->product_type_id);
        $this->assertSame(Product::TYPE_USER_ID, $supplier->fresh()->product_type_id, 'a supplier-sourced product is never retyped');
    }
}
