<?php

namespace Tests\Feature\Suppliers;

use App\Category;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\SupplierProduct;
use App\Services\Suppliers\SupplierRegistry;
use App\Subcategory;
use Tests\TestCase;

class FixSupplierProductTypesTest extends TestCase
{
    private const QUESTION = 'Change the type of 1 product(s)?';

    private function product(int $type, array $externalIds, ?string $source = 'swift'): Product
    {
        $category = Category::create(['slug' => 'types-' . uniqid(), 'is_active' => 1]);
        $sub = Subcategory::create(['slug' => 'types-sub-' . uniqid(), 'category_id' => $category->id, 'is_active' => 1]);
        $product = Product::create(['slug' => 'types-p-' . uniqid(), 'subcategory_id' => $sub->id, 'product_type_id' => $type, 'is_active' => 1]);
        foreach ($externalIds as $id) {
            ProductsVariation::create(['slug' => 'types-v-' . uniqid(), 'product_id' => $product->id, 'price' => 5, 'is_active' => 1,
                'external_source' => $id === null ? null : $source, 'external_id' => $id]);
        }

        return $product;
    }

    /** @param array<string,int> $types external id => type the supplier needs */
    private function catalog(array $types, bool $fails = false): void
    {
        $rows = [];
        foreach ($types as $id => $type) {
            $rows[] = new SupplierProduct(externalId: (string) $id, name: 'Row', categoryExternalId: 'c', categoryName: 'C', categoryImage: null,
                unitCost: 1.0, available: true, productTypeId: $type, qtyValues: null, externalType: null);
        }
        $connector = new class('swift', $rows, $fails) extends FakeMappedConnector {
            public function __construct(string $key, array $catalog, private bool $fails)
            {
                parent::__construct($key, $catalog);
            }

            public function fetchCatalog(): array
            {
                return $this->fails ? throw new \RuntimeException('down') : $this->catalog;
            }
        };
        $this->mock(SupplierRegistry::class, fn ($m) => $m->shouldReceive('enabled')->andReturn([$connector]));
    }

    private function typeOf(Product $product): int
    {
        return (int) Product::withoutGlobalScope('cms_draft_flag')->whereKey($product->id)->value('product_type_id');
    }

    public function test_without_fix_it_lists_and_changes_nothing(): void
    {
        $product = $this->product(Product::TYPE_USER_ID, ['a']);
        $this->catalog(['a' => Product::TYPE_PHONE]);

        $this->artisan('catalog:fix-types')->expectsOutputToContain('Nothing was changed')->assertSuccessful();

        $this->assertSame(Product::TYPE_USER_ID, $this->typeOf($product));
    }

    public function test_fix_changes_the_type_only_after_a_yes(): void
    {
        $product = $this->product(Product::TYPE_USER_ID, ['a', 'b']);
        $right = $this->product(Product::TYPE_CODE, ['c']);
        $this->catalog(['a' => Product::TYPE_PHONE, 'b' => Product::TYPE_PHONE, 'c' => Product::TYPE_CODE]);

        $this->artisan('catalog:fix-types', ['--fix' => true])->expectsConfirmation(self::QUESTION, 'no')->assertSuccessful();
        $this->assertSame(Product::TYPE_USER_ID, $this->typeOf($product));

        $this->artisan('catalog:fix-types', ['--fix' => true])->expectsConfirmation(self::QUESTION, 'yes')
            ->expectsOutputToContain('php artisan swift:sync')->assertSuccessful();
        $this->assertSame(Product::TYPE_PHONE, $this->typeOf($product));
        $this->assertSame(Product::TYPE_CODE, $this->typeOf($right));
        $this->assertSame(5.0, (float) $product->variations()->value('price'));
    }

    public function test_a_change_that_would_move_a_price_or_is_unclear_is_left_to_a_person(): void
    {
        $left = [
            $this->product(Product::TYPE_USER_ID, ['social']),       // price would become per 1,000
            $this->product(Product::TYPE_SOCIAL, ['phone']),
            $this->product(Product::TYPE_USER_ID, ['phone', 'code']), // options disagree
            $this->product(Product::TYPE_USER_ID, ['phone', null]),   // has a hand-made option
            $this->product(Product::TYPE_USER_ID, ['phone', 'gone']), // option not in the catalog
        ];
        $before = array_map(fn ($p) => $this->typeOf($p), $left);
        $this->catalog(['social' => Product::TYPE_SOCIAL, 'phone' => Product::TYPE_PHONE, 'code' => Product::TYPE_CODE]);

        $this->artisan('catalog:fix-types', ['--fix' => true])->expectsOutputToContain('0 can be fixed here, 5 by hand')->assertSuccessful();

        $this->assertSame($before, array_map(fn ($p) => $this->typeOf($p), $left));
    }

    public function test_a_fixed_pack_under_a_coin_product_and_hand_made_products_are_not_reported(): void
    {
        $this->product(Product::TYPE_COIN, ['pack']);
        $this->product(Product::TYPE_USER_ID, [null]);
        $this->catalog(['pack' => Product::TYPE_USER_ID]);

        $this->artisan('catalog:fix-types')->expectsOutputToContain('has the right type')->assertSuccessful();
    }

    public function test_a_supplier_that_does_not_answer_is_named_and_its_products_are_left_alone(): void
    {
        $product = $this->product(Product::TYPE_USER_ID, ['a']);
        $this->catalog(['a' => Product::TYPE_PHONE], fails: true);

        $this->artisan('catalog:fix-types', ['--fix' => true])->expectsOutputToContain('swift: catalog could not be read')->assertSuccessful();

        $this->assertSame(Product::TYPE_USER_ID, $this->typeOf($product));
    }

    public function test_only_limits_the_run_to_the_given_products(): void
    {
        $wanted = $this->product(Product::TYPE_USER_ID, ['a']);
        $other = $this->product(Product::TYPE_USER_ID, ['b']);
        $this->catalog(['a' => Product::TYPE_PHONE, 'b' => Product::TYPE_PHONE]);

        $this->artisan('catalog:fix-types', ['--fix' => true, '--only' => (string) $wanted->id])->expectsConfirmation(self::QUESTION, 'yes')->assertSuccessful();

        $this->assertSame(Product::TYPE_PHONE, $this->typeOf($wanted));
        $this->assertSame(Product::TYPE_USER_ID, $this->typeOf($other));
    }
}
