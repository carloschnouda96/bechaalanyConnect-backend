<?php

namespace Tests\Feature\Suppliers;

use App\Category;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\Connectors\AlloSharejleConnector;
use App\Services\Suppliers\Connectors\YassenConnector;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierProduct;
use App\Services\Suppliers\SupplierRegistry;
use App\Subcategory;
use App\SupplierCategory;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * A supplier category can hold fixed quotas (Yassen `package`, quantity 1) and a custom
 * counter (`amount`, a typed coin count) at once. They live on ONE coin product; the
 * storefront tells them apart with `is_custom_amount`, and the money formula is unchanged.
 */
class MixedCoinProductTest extends TestCase
{
    use CreatesCatalog;

    private function row(string $id, int $type, float $cost, ?array $qty, string $externalType): SupplierProduct
    {
        return new SupplierProduct($id, "Row {$id}", 'jawaker', 'Jawaker', null, $cost, true, $type, $qty, $externalType);
    }

    private function connector(array $rows): FakeMappedConnector
    {
        return new FakeMappedConnector('yassen', $rows);
    }

    public function test_yassen_platform_sources_are_derived_from_the_connector_class(): void
    {
        $this->assertEqualsCanonicalizing(['yassen', 'allosharejle'], SupplierRegistry::qtyMultiplierSources());
        $this->assertTrue(is_a(AlloSharejleConnector::class, YassenConnector::class, true));
    }

    public function test_only_a_player_id_row_may_sit_under_a_coin_product(): void
    {
        $this->assertTrue(SupplierCatalogSync::productAcceptsRow(Product::TYPE_COIN, Product::TYPE_COIN));
        $this->assertTrue(SupplierCatalogSync::productAcceptsRow(Product::TYPE_COIN, Product::TYPE_USER_ID));
        $this->assertFalse(SupplierCatalogSync::productAcceptsRow(Product::TYPE_USER_ID, Product::TYPE_COIN), 'overcharge direction');
        $this->assertFalse(SupplierCatalogSync::productAcceptsRow(Product::TYPE_COIN, Product::TYPE_PHONE));
        $this->assertFalse(SupplierCatalogSync::productAcceptsRow(Product::TYPE_COIN, Product::TYPE_SOCIAL));
        $this->assertFalse(SupplierCatalogSync::productAcceptsRow(Product::TYPE_PHONE, Product::TYPE_COIN));
    }

    public function test_a_grouped_category_mixing_packages_and_a_counter_becomes_one_coin_product(): void
    {
        // The package comes FIRST in the feed: it must not decide the product's type.
        $connector = $this->connector([
            $this->row('p1', Product::TYPE_USER_ID, 0.40, ['min' => 1, 'max' => 1], 'package'),
            $this->row('p2', Product::TYPE_USER_ID, 4.00, ['min' => 1, 'max' => 1], 'package'),
            $this->row('a1', Product::TYPE_COIN, 0.00001, ['min' => 2500, 'max' => 1000000], 'amount'),
        ]);

        $sync = new SupplierCatalogSync();
        $sync->sync($connector, true);
        SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', 'yassen')->get()
            ->each(fn ($c) => $c->forceFill(['import_enabled' => true, 'group_as_single_product' => true])->save());

        $summary = $sync->sync($connector);

        $this->assertSame(0, $summary['errors'], json_encode($sync->issues()));

        $product = Product::withoutGlobalScope('cms_draft_flag')->where('external_id', 'group:jawaker')->firstOrFail();
        $this->assertSame(Product::TYPE_COIN, (int) $product->product_type_id);

        $rows = ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('product_id', $product->id)->get()->keyBy('external_id');
        $this->assertCount(3, $rows);
        $this->assertNull($rows['p1']->unit_amount, 'a fixed package is sold as one unit');
        $this->assertNotNull($rows['a1']->unit_amount);

        $this->assertFalse($rows['p1']->fresh()->load('product')->isCustomAmount());
        $this->assertTrue($rows['a1']->fresh()->load('product')->isCustomAmount());
    }

    public function test_a_coin_row_is_still_refused_under_a_player_id_product(): void
    {
        $subcategory = Subcategory::create(['slug' => 'mx-' . uniqid(), 'category_id' => Category::create(['slug' => 'mxc-' . uniqid(), 'is_active' => 1])->id, 'is_active' => 1]);
        $product = Product::create(['slug' => 'mxp-' . uniqid(), 'subcategory_id' => $subcategory->id, 'product_type_id' => Product::TYPE_USER_ID, 'is_active' => 1]);

        $connector = $this->connector([$this->row('a1', Product::TYPE_COIN, 0.00001, ['min' => 2500, 'max' => 1000000], 'amount')]);
        $sync = new SupplierCatalogSync();
        $sync->sync($connector, true);
        SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', 'yassen')->get()
            ->each(fn ($c) => $c->forceFill(['import_enabled' => true, 'product_id' => $product->id])->save());

        $summary = $sync->sync($connector);

        $this->assertSame(1, $summary['errors']);
        $this->assertSame('mapped_type_mismatch', $sync->issues()[0]['code']);
    }

    public function test_the_charge_is_right_for_both_kinds_of_row_on_one_product(): void
    {
        $user = User::create([
            'username' => 'mix_' . uniqid(), 'email' => 'mix_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1, 'credits_balance' => 100,
            'total_purchases' => 0, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);

        $fixed = $this->createVariation(4.00, Product::TYPE_COIN);
        $fixed->forceFill(['external_qty_values' => ['min' => 1, 'max' => 1]])->save();
        $counter = ProductsVariation::create([
            'slug' => 'ctr-' . uniqid(), 'product_id' => $fixed->product_id, 'price' => 2.00, 'cost_price' => 1.0,
            'is_active' => 1, 'unit_amount' => 10000, 'external_qty_values' => ['min' => 2500, 'max' => 1000000],
        ]);

        $this->assertFalse($fixed->fresh()->load('product')->isCustomAmount());
        $this->assertTrue($counter->fresh()->load('product')->isCustomAmount());

        $this->actingAs($user, 'sanctum');

        // A fixed quota is one unit: its own price.
        $this->postJson('/api/en/save-order', ['product_variation_id' => $fixed->id, 'quantity' => 1, 'recipient_user' => 'p1'])->assertCreated();
        // The counter: $2.00 per 10,000 coins, 25,000 coins = $5.00.
        $this->postJson('/api/en/save-order', ['product_variation_id' => $counter->id, 'quantity' => 25000, 'recipient_user' => 'p1'])->assertCreated();
        // The fixed quota refuses a free amount, the counter refuses below its minimum.
        $this->postJson('/api/en/save-order', ['product_variation_id' => $fixed->id, 'quantity' => 5, 'recipient_user' => 'p1'])->assertStatus(422);
        $this->postJson('/api/en/save-order', ['product_variation_id' => $counter->id, 'quantity' => 100, 'recipient_user' => 'p1'])->assertStatus(422);

        $totals = Order::where('users_id', $user->id)->orderBy('id')->pluck('total_price')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([4.0, 5.0], $totals);
        $this->assertEquals(91.0, (float) $user->fresh()->credits_balance);
    }
}
