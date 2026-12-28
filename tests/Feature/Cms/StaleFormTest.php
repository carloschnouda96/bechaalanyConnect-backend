<?php

namespace Tests\Feature\Cms;

use App\Models\User;
use App\Product;
use App\ProductsVariation;
use App\Support\CmsRecordVersion;
use App\UserType;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** A form left open must not write old values over what a colleague or the supplier changed since. */
class StaleFormTest extends TestCase
{
    use ActsAsCmsAdmin;
    use CreatesCatalog;

    /** The version the open form carries, read from the page itself. */
    private function opened(string $path): string
    {
        $html = $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl($path . '/edit'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/field\.value = "([0-9a-f]{32})"/', $html, $found), 'The form carries no record version.');

        return $found[1];
    }

    private function save(string $path, array $data)
    {
        return $this->actingAs($this->cmsAdmin(), 'admin')->putJson($this->cmsUrl($path), $data + ['draft_cms_field' => 0]);
    }

    private function variationForm(ProductsVariation $variation, array $more = []): array
    {
        return $more + [
            'slug' => $variation->slug, 'product_id' => $variation->product_id, 'is_active' => 'on', 'price' => (string) $variation->price, 'cost_price' => (string) $variation->cost_price,
            'profit_percentage' => (string) $variation->profit_percentage, 'unit_amount' => '', 'min_quantity' => '', 'max_quantity' => '', 'pricing_mode' => 'percent',
            'en' => ['name' => 'Name', 'description' => '', 'unit_label' => ''], 'ar' => ['name' => 'اسم', 'description' => '', 'unit_label' => ''],
        ];
    }

    private function supplierVariation(): ProductsVariation
    {
        $variation = $this->createVariation(2.2, 2, true, Product::SUPPLIER_AVAILABLE);
        DB::table('products_variations')->where('id', $variation->id)->update(['external_source' => 'yassen', 'external_id' => 'v-' . uniqid(), 'cost_price' => 2, 'external_price' => 2, 'profit_percentage' => 10, 'manual_price' => 0]);

        return ProductsVariation::find($variation->id);
    }

    public function test_an_old_variation_form_is_refused_after_a_colleague_changed_it(): void
    {
        $variation = $this->createVariation(5);
        $path = 'products-variations/' . $variation->id;

        foreach ([['is_active' => 0], ['price' => 3.5, 'manual_price' => 1], ['cost_price' => 4], ['max_quantity' => 3]] as $change) {
            $version = $this->opened($path);
            $form = $this->variationForm($variation->fresh(), ['record_version' => $version]);
            DB::table('products_variations')->where('id', $variation->id)->update($change);
            $before = (array) DB::table('products_variations')->find($variation->id);

            $this->save($path, $form)->assertStatus(422)->assertJsonValidationErrors('record_version');

            $this->assertSame($before, (array) DB::table('products_variations')->find($variation->id), json_encode($change));
        }
    }

    public function test_an_old_variation_form_is_refused_after_the_name_changed(): void
    {
        $variation = $this->createVariation(5);
        $path = 'products-variations/' . $variation->id;
        $version = $this->opened($path);
        $variation->translateOrNew('en')->name = 'New name';
        $variation->save();

        $this->save($path, $this->variationForm($variation, ['record_version' => $version]))->assertStatus(422);
        $this->assertSame('New name', $variation->fresh()->translate('en')->name);
    }

    /** The sync runs every hour: it must neither block the save nor be undone by it. */
    public function test_a_save_after_a_supplier_sync_is_accepted_and_keeps_the_new_cost(): void
    {
        $variation = $this->supplierVariation();
        $path = 'products-variations/' . $variation->id;
        $version = $this->opened($path);
        DB::table('products_variations')->where('id', $variation->id)->update(['cost_price' => 5, 'external_price' => 5, 'price' => 5.5, 'supplier_status' => Product::SUPPLIER_OUT_OF_STOCK]);

        $this->save($path, $this->variationForm($variation, ['record_version' => $version, 'manual_product' => 0]))->assertOk();

        $saved = ProductsVariation::find($variation->id);
        $this->assertEquals([5, 5.5, 0], [(float) $saved->cost_price, (float) $saved->price, (int) $saved->manual_price]);
        $this->assertSame('اسم', $saved->translate('ar')->name);
    }

    /** The browser can post what it likes: a supplier's cost is the supplier's. */
    public function test_a_supplier_cost_is_never_taken_from_the_form(): void
    {
        $variation = $this->supplierVariation();

        $this->save('products-variations/' . $variation->id, $this->variationForm($variation, ['cost_price' => '0.01']))->assertOk();

        $this->assertEquals(2, (float) $variation->fresh()->cost_price);
        $this->assertEquals(2.2, (float) $variation->fresh()->price);
    }

    public function test_a_variation_saved_twice_from_a_fresh_form_is_accepted(): void
    {
        $variation = $this->createVariation(5);
        $path = 'products-variations/' . $variation->id;

        foreach (['4', '6'] as $cost) {
            $this->save($path, $this->variationForm($variation, ['record_version' => $this->opened($path), 'cost_price' => $cost]))->assertOk();
            $this->assertEquals($cost, $variation->fresh()->cost_price);
        }
    }

    public function test_an_old_product_form_is_refused_but_a_stock_change_does_not_block_it(): void
    {
        $product = $this->createVariation(5, 2, true, Product::SUPPLIER_AVAILABLE)->product;
        DB::table('products')->where('id', $product->id)->update(['image' => 'x.png']);
        $path = 'products/' . $product->id;
        $form = ['slug' => $product->slug, 'subcategory_id' => $product->subcategory_id, 'product_type_id' => 2, 'is_active' => 'on', 'en' => ['name' => 'P', 'description' => ''], 'ar' => ['name' => 'P', 'description' => '']];

        $version = $this->opened($path);
        DB::table('products')->where('id', $product->id)->update(['supplier_status' => Product::SUPPLIER_OUT_OF_STOCK]);
        $this->save($path, $form + ['record_version' => $version])->assertOk();

        $version = $this->opened($path);
        DB::table('products')->where('id', $product->id)->update(['is_active' => 0]);
        $this->save($path, $form + ['record_version' => $version])->assertStatus(422);
        $this->assertSame(0, (int) $product->fresh()->is_active);
    }

    public function test_an_old_customer_form_does_not_restore_a_price_tier_or_api_access(): void
    {
        $type = UserType::create(['slug' => 'tier-' . uniqid()]);
        $user = User::create(['username' => 'st_' . uniqid(), 'email' => 'st_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'email_verified' => 1,
            'credits_balance' => 50, 'total_purchases' => 0, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED, 'user_types_id' => $type->id]);
        $user->forceFill(['api_enabled' => 1])->save();
        $path = 'users/' . $user->id;
        $form = ['username' => $user->username, 'email' => $user->email, 'email_verified' => 'on', 'user_types_id' => $type->id, 'api_enabled' => 'on', 'business_name' => 'Shop'];

        // A purchase meanwhile is not a change staff could overwrite.
        $version = $this->opened($path);
        DB::table('users')->where('id', $user->id)->update(['credits_balance' => 10, 'total_purchases' => 40]);
        $this->save($path, $form + ['record_version' => $version])->assertOk();
        $this->assertEquals(10, $user->fresh()->credits_balance);

        $version = $this->opened($path);
        DB::table('users')->where('id', $user->id)->update(['user_types_id' => null, 'api_enabled' => 0]);
        $this->save($path, $form + ['record_version' => $version])->assertStatus(422)->assertJsonValidationErrors('record_version');

        $this->assertNull($user->fresh()->user_types_id);
        $this->assertSame(0, (int) $user->fresh()->api_enabled);
    }

    /** Orders and top-ups were covered before: their version must not change with this. */
    public function test_the_version_of_an_order_is_unchanged(): void
    {
        $order = (new \App\Order())->forceFill(['id' => 7, 'statuses_id' => 3, 'total_price' => '5.00', 'quantity' => 1, 'code' => null]);
        $parts = ['statuses_id' => '3', 'total_price' => '5.00', 'quantity' => '1', 'code' => null];

        $this->assertSame(substr(hash('sha256', 'orders|7|' . json_encode($parts)), 0, 32), CmsRecordVersion::of($order));
    }
}
