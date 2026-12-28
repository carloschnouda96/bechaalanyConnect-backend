<?php

namespace Tests\Feature;

use App\CreditsTransfer;
use App\CreditsType;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Subcategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** Search, "From" prices, list filters and the order rejection reason (storefront review, Dec 2026). */
class StorefrontFindingsTest extends TestCase
{
    use CreatesCatalog;

    private function customer(?int $type = null): User
    {
        $user = User::create([
            'username' => 'sf_' . uniqid(),
            'email' => 'sf_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['user_types_id' => $type])->save();

        return $user;
    }

    private function userType(): int
    {
        return DB::table('user_types')->insertGetId(['slug' => 'sf-' . uniqid()]);
    }

    private function order(User $user, ProductsVariation $variation, int $status, array $extra = []): Order
    {
        return Order::create($extra + [
            'users_id' => $user->id, 'product_variation_id' => $variation->id, 'quantity' => 1,
            'total_price' => 5, 'statuses_id' => $status, 'credits_applied_status' => $status,
        ]);
    }

    private function translate(string $table, string $key, int $id, string $locale, string $column, string $value): void
    {
        DB::table($table)->insert([$key => $id, 'locale' => $locale, $column => $value]);
    }

    private function option(Product $product, float $price, array $extra = []): ProductsVariation
    {
        return ProductsVariation::create($extra + ['slug' => 'o-' . uniqid(), 'product_id' => $product->id, 'price' => $price, 'is_active' => 1]);
    }

    private function searched(string $term, string $locale = 'en', array $headers = [])
    {
        return collect($this->withHeaders($headers)->getJson("/api/{$locale}/search?limit=50&name=" . urlencode($term))->assertOk()->json());
    }

    // -------------------------------------------------------------- filters

    public function test_order_tabs_match_the_delivery_status_and_never_show_another_customers_orders(): void
    {
        $mine = $this->customer();
        $other = $this->customer();
        $manual = $this->createVariation();
        $supplier = $this->createVariation();
        $supplier->forceFill(['external_source' => 'yassen', 'external_id' => 'x-' . uniqid()])->save();

        foreach ([$mine, $other] as $user) {
            foreach ([$manual, $supplier] as $variation) {
                foreach ([Order::STATUS_APPROVED, Order::STATUS_REJECTED, Order::STATUS_PENDING] as $status) {
                    $this->order($user, $variation, $status);
                }
            }
        }

        Sanctum::actingAs($mine);
        $expected = ['accepted' => ['delivered'], 'rejected' => ['rejected'], 'pending' => ['pending', 'processing']];
        $counts = ['accepted' => 1, 'rejected' => 2, 'pending' => 3];

        foreach ($expected as $tab => $statuses) {
            $rows = $this->getJson("/api/en/user/orders?limit=100&status={$tab}")->assertOk();
            $this->assertSame($counts[$tab], $rows->json('total'), $tab);
            foreach ($rows->json('orders') as $row) {
                $this->assertSame($mine->id, (int) $row['users_id']);
                $this->assertContains($row['delivery_status'], $statuses);
            }
        }

        $this->assertSame(6, $this->getJson('/api/en/user/orders')->json('total'));
        $this->getJson('/api/en/user/orders?status=anything')->assertStatus(422);
        $this->assertLessThan(500, $this->getJson('/api/en/user/orders?status[]=pending')->status());
    }

    public function test_payment_tabs_filter_the_customers_own_top_ups(): void
    {
        $mine = $this->customer();
        $other = $this->customer();
        $type = CreditsType::first() ?? CreditsType::create(['slug' => 'sf-' . uniqid()]);

        foreach ([$mine, $other] as $user) {
            foreach ([1, 2, 2, 3] as $status) {
                CreditsTransfer::create(['users_id' => $user->id, 'credits_types_id' => $type->id, 'amount' => 5, 'statuses_id' => $status, 'credits_applied_status' => $status]);
            }
        }

        Sanctum::actingAs($mine);
        foreach (['accepted' => 1, 'rejected' => 2, 'pending' => 1] as $tab => $count) {
            $this->assertSame($count, $this->getJson("/api/en/user/credits?status={$tab}")->assertOk()->json('total'), $tab);
        }
        $this->getJson('/api/en/user/credits?status=x')->assertStatus(422);
    }

    // --------------------------------------------------------------- search

    public function test_search_finds_a_product_by_its_category_and_by_separate_words_in_any_language(): void
    {
        $tag = 'Zq' . substr(uniqid(), -6);
        $product = $this->createVariation()->product;
        $this->translate('products_translations', 'product_id', $product->id, 'en', 'name', "{$tag} Diamonds");
        $this->translate('subcategories_translations', 'subcategory_id', $product->subcategory_id, 'en', 'title', "Sub{$tag} Games");
        $this->translate('categories_translations', 'category_id', $product->subcategory->category_id, 'ar', 'title', "العاب {$tag}");

        $other = $this->createVariation()->product;
        $this->translate('products_translations', 'product_id', $other->id, 'en', 'name', "{$tag} Coins");

        $this->assertTrue($this->searched("diamonds {$tag}")->contains('id', $product->id), 'any word order');
        $this->assertTrue($this->searched("Sub{$tag}")->contains('id', $product->id), 'subcategory name');
        $this->assertTrue($this->searched("العاب {$tag}")->contains('id', $product->id), 'category name');
        $this->assertTrue($this->searched("{$tag} Diamonds", 'ar')->contains('id', $product->id), 'English name on the Arabic page');
        $this->assertFalse($this->searched("diamonds {$tag}")->contains('id', $other->id), 'every word must match');
        $this->assertTrue($this->searched("{$tag}diamonds")->contains('id', $product->id), 'a name written with a space, typed without it');
        $this->assertSame([], $this->searched("{$tag} %")->all(), 'wildcards are plain characters');
    }

    public function test_product_name_matches_come_before_category_matches(): void
    {
        $tag = 'Zr' . substr(uniqid(), -6);
        $byCategory = $this->createVariation()->product;
        $this->translate('products_translations', 'product_id', $byCategory->id, 'en', 'name', 'Something');
        $this->translate('subcategories_translations', 'subcategory_id', $byCategory->subcategory_id, 'en', 'title', $tag);
        $byName = $this->createVariation()->product;
        $this->translate('products_translations', 'product_id', $byName->id, 'en', 'name', $tag);
        DB::table('products')->where('id', $byCategory->id)->update(['ht_pos' => 1]);
        DB::table('products')->where('id', $byName->id)->update(['ht_pos' => 2]);

        $this->assertSame([$byName->id, $byCategory->id], $this->searched($tag)->pluck('id')->all());
    }

    public function test_search_never_lists_a_product_hidden_from_the_viewer(): void
    {
        $tag = 'Zs' . substr(uniqid(), -6);
        $product = $this->createVariation()->product;
        $this->translate('subcategories_translations', 'subcategory_id', $product->subcategory_id, 'en', 'title', $tag);
        $this->assertCount(1, $this->searched($tag));

        DB::table('product_visibility')->insert(['product_id' => $product->id, 'public' => 0]);
        $this->assertCount(0, $this->searched($tag));
    }

    // --------------------------------------------------------- from prices

    private function listed(Product $product): array
    {
        $url = "/api/en/categories/{$product->subcategory->category->slug}/{$product->subcategory->slug}";

        return collect($this->getJson($url)->assertOk()->json('products'))->firstWhere('id', $product->id);
    }

    public function test_from_price_is_the_cheapest_option_the_viewer_can_buy(): void
    {
        $product = $this->createVariation(9)->product;
        $cheap = $this->option($product, 4);
        $this->option($product, 0);
        $this->option($product, 1, ['is_active' => 0]);
        $hidden = $this->option($product, 2);
        DB::table('variation_visibility')->insert(['products_variations_id' => $hidden->id, 'public' => 0]);

        $row = $this->listed($product);
        $this->assertEquals(4, $row['from_price']);
        $this->assertNull($row['from_price_unit']);

        foreach (['variations', 'cost_price', 'price_variations', 'profit_percentage'] as $secret) {
            $this->assertArrayNotHasKey($secret, $row);
        }

        $type = $this->userType();
        DB::table('product_price_variations')->insert(['products_variations_id' => $cheap->id, 'user_types_id' => $type, 'price' => 3]);
        $this->assertEquals(4, $this->listed($product)['from_price'], 'a guest never sees a tier price');

        Sanctum::actingAs($this->customer($type));
        $this->assertEquals(3, $this->listed($product)['from_price']);
    }

    public function test_from_price_of_a_typed_quantity_is_quoted_per_unit(): void
    {
        $product = $this->createVariation(2.9, Product::TYPE_SOCIAL)->product;
        ProductsVariation::where('product_id', $product->id)->update(['unit_amount' => 1000]);

        $row = $this->listed($product);
        $this->assertEquals(2.9, $row['from_price']);
        $this->assertSame(1000, $row['from_price_unit']);
    }

    public function test_from_price_ignores_a_type_any_amount_row(): void
    {
        $product = $this->createVariation(5, Product::TYPE_PHONE)->product;
        $custom = $this->option($product, 0.5);
        $custom->forceFill(['input_fields' => [['key' => 'amount', 'kind' => 'amount', 'required' => true, 'range' => ['min' => 0.5, 'max' => 50, 'step' => 0.5, 'chunk' => 3]]]])->save();

        $this->assertEquals(5, $this->listed($product)['from_price']);
    }

    public function test_from_prices_cost_the_same_queries_for_any_number_of_products(): void
    {
        $product = $this->createVariation()->product;
        $count = function () use ($product) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->listed($product);

            return count(DB::getQueryLog());
        };
        $count();
        $one = $count();

        foreach (range(1, 5) as $i) {
            $extra = Product::create(['slug' => 'p-' . uniqid(), 'subcategory_id' => $product->subcategory_id, 'product_type_id' => 2, 'is_active' => 1]);
            $this->option($extra, 3);
        }

        $this->assertSame($one, $count());
    }

    public function test_a_subcategory_with_nothing_to_buy_is_not_listed_but_still_opens(): void
    {
        $product = $this->createVariation()->product;
        $category = $product->subcategory->category;
        $empty = Subcategory::create(['slug' => 'e-' . uniqid(), 'category_id' => $category->id, 'is_active' => 1]);

        $ids = collect($this->getJson("/api/en/categories/{$category->slug}")->assertOk()->json('subcategories'))->pluck('id');
        $this->assertSame([$product->subcategory_id], $ids->all());
        $this->getJson("/api/en/categories/{$category->slug}/{$empty->slug}")->assertOk();
    }

    // -------------------------------------------------------------- reason

    public function test_the_customer_sees_the_reason_only_while_the_order_is_rejected(): void
    {
        $user = $this->customer();
        $order = $this->order($user, $this->createVariation(), Order::STATUS_REJECTED, ['rejected_reason' => 'Wrong ID']);
        Sanctum::actingAs($user);

        $this->assertSame('Wrong ID', $this->getJson("/api/en/user/orders/{$order->id}")->assertOk()->json('order.rejected_reason')
            ?? $this->getJson("/api/en/user/orders/{$order->id}")->json('rejected_reason'));

        $order->update(['statuses_id' => Order::STATUS_PENDING]);
        $this->assertStringNotContainsString('Wrong ID', $this->getJson("/api/en/user/orders/{$order->id}")->getContent());
        $this->assertStringNotContainsString('Wrong ID', $this->getJson('/api/en/user/orders')->getContent());
    }

    private function bulk(array $data)
    {
        $admin = new \Hellotreedigital\Cms\Models\Admin();
        $admin->forceFill(['name' => 'SF', 'email' => uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'admin_role_id' => null])->save();

        return $this->actingAs($admin->refresh(), 'admin')
            ->put('/' . config('hellotree.cms_route_prefix') . '/orders/bulk-status', $data);
    }

    public function test_bulk_reject_saves_the_reason_and_undoing_the_rejection_clears_it(): void
    {
        $user = $this->customer();
        $variation = $this->createVariation();
        $first = $this->order($user, $variation, Order::STATUS_PENDING, ['rejected_reason' => 'old text']);
        $second = $this->order($user, $variation, Order::STATUS_PENDING);

        $this->bulk(['ids' => "{$second->id}", 'statuses_id' => Order::STATUS_REJECTED, 'rejected_reason' => 'Number not active'])->assertRedirect();
        $this->assertSame('Number not active', $second->fresh()->rejected_reason);

        $this->bulk(['ids' => "{$first->id}", 'statuses_id' => Order::STATUS_REJECTED, 'rejected_reason' => ' '])->assertRedirect();
        $this->assertNull($first->fresh()->rejected_reason, 'an empty reason replaces an old one');

        $this->bulk(['ids' => "{$second->id}", 'statuses_id' => Order::STATUS_PENDING, 'rejected_reason' => 'ignored'])->assertRedirect();
        $this->assertNull($second->fresh()->rejected_reason);
    }

    public function test_the_rejection_email_shows_an_escaped_reason_but_not_for_a_supplier_failure(): void
    {
        $user = $this->customer();
        $order = $this->order($user, $this->createVariation(), Order::STATUS_REJECTED, ['rejected_reason' => '<b>Wrong</b> ID']);

        $html = view('emails.order-rejected', ['user' => $user, 'order' => $order, 'supplierFailed' => false])->render();
        $this->assertStringContainsString('&lt;b&gt;Wrong&lt;/b&gt; ID', $html);
        $this->assertStringNotContainsString('<b>Wrong', $html);

        $this->assertStringNotContainsString('Wrong', view('emails.order-rejected', ['user' => $user, 'order' => $order, 'supplierFailed' => true])->render());

        $order->rejected_reason = null;
        $this->assertStringNotContainsString(__('emails.order_rejected.reason_label'), view('emails.order-rejected', ['user' => $user, 'order' => $order, 'supplierFailed' => false])->render());
    }

    public function test_the_reason_field_is_registered_so_a_cms_page_save_keeps_the_column(): void
    {
        $fields = json_decode(DB::table('cms_pages')->where('route', 'orders')->value('fields'), true);
        $field = collect($fields)->firstWhere('name', 'rejected_reason');

        $this->assertNotNull($field);
        $this->assertSame(0, $field['hide_edit']);
        $this->assertTrue(Schema::hasColumn('orders', 'rejected_reason'));
    }
}
