<?php

namespace Tests\Feature\Catalog;

use App\ApiKey;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductPriceVariation;
use App\ProductsVariation;
use App\Services\Catalog\CatalogVisibility;
use App\UserType;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * An admin controls which user types may see each product and each variation. No rule =
 * everyone; a rule is an allow-list. The storefront, search, the reseller API and order
 * placement all follow it, and a hidden item looks exactly like one that does not exist.
 */
class CatalogVisibilityTest extends TestCase
{
    use CreatesCatalog;

    private function userType(): UserType
    {
        $type = UserType::create(['slug' => 'vis-' . uniqid()]);
        DB::table('user_types_translations')->insert(['user_type_id' => $type->id, 'locale' => 'en', 'title' => 'Shop ' . $type->id]);

        return $type->refresh();
    }

    private function customer(?UserType $type = null, float $balance = 100): User
    {
        $user = User::create([
            'username' => 'vis_' . uniqid(),
            'email' => 'vis_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => $balance,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
            'user_types_id' => $type?->id,
        ]);

        return $user;
    }

    /**
     * The test client reuses one application, whose auth guards remember the first user they
     * resolved, and withToken() sticks to every later request: reset both for each request.
     */
    private function asUser(User $user): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    private function guest(): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }

    private function url(ProductsVariation $variation): string
    {
        $product = $variation->product;

        return sprintf('/api/en/categories/%s/%s/%s', $product->subcategory->category->slug, $product->subcategory->slug, $product->slug);
    }

    private function listUrl(ProductsVariation $variation): string
    {
        $sub = $variation->product->subcategory;

        return sprintf('/api/en/categories/%s/%s', $sub->category->slug, $sub->slug);
    }

    private function restrict(string $kind, int $id, ?array $audience): void
    {
        app(CatalogVisibility::class)->set($kind, $id, $audience);
    }

    public function test_an_unrestricted_product_is_visible_to_everyone(): void
    {
        $variation = $this->createVariation();

        $this->guest()->getJson($this->url($variation))->assertOk();
        $this->asUser($this->customer($this->userType()))->getJson($this->url($variation))->assertOk();
    }

    /** The category page's card says what THIS viewer finds inside, and never hints at the rest. */
    public function test_a_category_card_counts_and_prices_only_what_the_viewer_can_see(): void
    {
        $shop = $this->userType();
        $open = $this->createVariation(7);
        $hidden = Product::create(['slug' => 'p-' . uniqid(), 'subcategory_id' => $open->product->subcategory_id, 'product_type_id' => 2, 'is_active' => 1]);
        ProductsVariation::create(['slug' => 'v-' . uniqid(), 'product_id' => $hidden->id, 'price' => 3, 'is_active' => 1]);
        $this->restrict(CatalogVisibility::PRODUCT, $hidden->id, ['types' => [$shop->id]]);
        $url = '/api/en/categories/' . $open->product->subcategory->category->slug;

        $card = $this->guest()->getJson($url)->assertOk()->json('subcategories.0');
        $this->assertSame(1, $card['products_count']);
        $this->assertEquals(7, $card['from_price'], 'one product: the card opens it, so it shows its price');

        $card = $this->asUser($this->customer($shop))->getJson($url)->assertOk()->json('subcategories.0');
        $this->assertSame(2, $card['products_count']);
        $this->assertNull($card['from_price']);
    }

    public function test_a_restricted_product_is_visible_only_to_its_user_types(): void
    {
        $shop = $this->userType();
        $other = $this->userType();
        $variation = $this->createVariation();
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['types' => [$shop->id]]);

        $this->guest()->getJson($this->url($variation))->assertNotFound();
        $this->asUser($this->customer())->getJson($this->url($variation))->assertNotFound();
        $this->asUser($this->customer($other))->getJson($this->url($variation))->assertNotFound();
        $this->asUser($this->customer($shop))->getJson($this->url($variation))->assertOk();
    }

    public function test_a_guest_allowance_admits_guests_and_customers_without_a_type(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation();
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['public' => true, 'types' => []]);

        $this->guest()->getJson($this->url($variation))->assertOk();
        $this->asUser($this->customer())->getJson($this->url($variation))->assertOk();
        $this->asUser($this->customer($shop))->getJson($this->url($variation))->assertNotFound();
    }

    public function test_a_hidden_product_is_left_out_of_lists_search_and_the_homepage(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation();
        $variation->product->update(['name' => 'Zebrafish' . uniqid()]);
        $name = $variation->product->fresh()->translate('en')->name ?? null;
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['types' => [$shop->id]]);

        $ids = fn ($response) => collect($response->assertOk()->json('products'))->pluck('id');

        $this->assertFalse($ids($this->guest()->getJson($this->listUrl($variation)))->contains($variation->product_id));
        $this->assertTrue($ids($this->asUser($this->customer($shop))->getJson($this->listUrl($variation)))->contains($variation->product_id));

        $latest = fn ($response) => collect($response->assertOk()->json('latest_products'))->pluck('id');
        $this->assertFalse($latest($this->guest()->getJson('/api/en/home'))->contains($variation->product_id));
        $this->assertTrue($latest($this->asUser($this->customer($shop))->getJson('/api/en/home'))->contains($variation->product_id));
    }

    public function test_a_hidden_variation_is_absent_and_a_product_with_only_hidden_variations_is_not_listed(): void
    {
        $shop = $this->userType();
        $first = $this->createVariation(5.00);
        $second = ProductsVariation::create([
            'slug' => 'second-' . uniqid(), 'product_id' => $first->product_id, 'price' => 8.00, 'cost_price' => 4.00, 'is_active' => 1,
        ]);

        $this->restrict(CatalogVisibility::VARIATION, $second->id, ['types' => [$shop->id]]);

        $guestIds = collect($this->guest()->getJson($this->url($first))->assertOk()->json('product_variations'))->pluck('id');
        $this->assertSame([$first->id], $guestIds->all());

        $shopIds = collect($this->asUser($this->customer($shop))->getJson($this->url($first))->assertOk()->json('product_variations'))->pluck('id');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $shopIds->all());

        // Hide the only other variation too: for a guest nothing is left to buy.
        $this->restrict(CatalogVisibility::VARIATION, $first->id, ['types' => [$shop->id]]);

        $this->guest()->getJson($this->url($first))->assertNotFound();
        $listed = collect($this->guest()->getJson($this->listUrl($first))->assertOk()->json('products'))->pluck('id');
        $this->assertFalse($listed->contains($first->product_id));
    }

    public function test_only_the_viewers_own_tier_price_is_sent(): void
    {
        $shop = $this->userType();
        $other = $this->userType();
        $variation = $this->createVariation(10.00);
        ProductPriceVariation::create(['products_variations_id' => $variation->id, 'user_types_id' => $shop->id, 'price' => 7.00]);
        ProductPriceVariation::create(['products_variations_id' => $variation->id, 'user_types_id' => $other->id, 'price' => 6.00]);

        $tiers = fn ($response) => collect($response->assertOk()->json('product_variations.0.price_variations'))->pluck('user_types_id')->all();

        $this->assertSame([], $tiers($this->guest()->getJson($this->url($variation))));
        $this->assertSame([$shop->id], $tiers($this->asUser($this->customer($shop))->getJson($this->url($variation))));
        $this->assertSame([], $tiers($this->asUser($this->customer())->getJson($this->url($variation))));
    }

    public function test_an_invalid_token_is_a_guest_not_an_error(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation();
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['types' => [$shop->id]]);

        $this->guest()->withToken('999|not-a-real-token')->getJson($this->url($variation))->assertNotFound();
        $this->guest()->withToken('999|not-a-real-token')->getJson('/api/en/home')->assertOk();
    }

    public function test_catalog_responses_are_never_shared_between_viewers(): void
    {
        $response = $this->guest()->getJson('/api/en/home')->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Authorization', $response->headers->get('Vary'));
    }

    public function test_a_customer_cannot_order_a_variation_hidden_from_their_type(): void
    {
        $shop = $this->userType();
        $other = $this->userType();
        $variation = $this->createVariation(5.00);
        $this->restrict(CatalogVisibility::VARIATION, $variation->id, ['types' => [$shop->id]]);

        $blocked = $this->customer($other);
        $this->asUser($blocked)->postJson('/api/en/save-order', ['product_variation_id' => $variation->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'product_unavailable');
        $this->assertSame(0, Order::where('users_id', $blocked->id)->count());
        $this->assertEquals(100, $blocked->fresh()->credits_balance);

        $allowed = $this->customer($shop);
        $this->asUser($allowed)->postJson('/api/en/save-order', ['product_variation_id' => $variation->id, 'quantity' => 1])->assertCreated();
    }

    public function test_the_reseller_catalog_and_orders_follow_the_same_rule(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation(5.00);
        $this->restrict(CatalogVisibility::VARIATION, $variation->id, ['types' => [$shop->id]]);

        $make = function (?UserType $type) {
            $user = $this->customer($type);
            $user->forceFill(['api_enabled' => true])->save();

            return ApiKey::issue($user, 'test')[1];
        };
        $guestKey = $make(null);
        $shopKey = $make($shop);

        $this->guest()->withToken($guestKey)->getJson('/api/v1/products/' . $variation->id)->assertNotFound();
        $this->guest()->withToken($shopKey)->getJson('/api/v1/products/' . $variation->id)->assertOk();

        $listed = fn (string $key) => collect($this->guest()->withToken($key)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->pluck('variations')->flatten(1)->pluck('id');
        $this->assertFalse($listed($guestKey)->contains($variation->id));
        $this->assertTrue($listed($shopKey)->contains($variation->id));

        $this->guest()->withToken($guestKey)->postJson('/api/v1/orders', ['variation_id' => $variation->id, 'quantity' => 1, 'client_order_id' => 'A1'])
            ->assertStatus(422);
    }

    public function test_deleting_a_user_type_never_makes_a_restricted_item_public(): void
    {
        $shop = $this->userType();
        $keep = $this->userType();
        $variation = $this->createVariation();
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['types' => [$shop->id, $keep->id]]);

        $shop->delete();

        $this->guest()->getJson($this->url($variation))->assertNotFound();
        $this->assertSame([$keep->id], app(CatalogVisibility::class)->get(CatalogVisibility::PRODUCT, $variation->product_id)['types']);
    }

    public function test_an_empty_audience_is_refused_and_clearing_returns_to_everyone(): void
    {
        $variation = $this->createVariation();
        $service = app(CatalogVisibility::class);

        try {
            $service->set(CatalogVisibility::PRODUCT, $variation->product_id, ['public' => false, 'types' => []]);
            $this->fail('An empty allow-list must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('audience', $e->errors());
        }

        $service->set(CatalogVisibility::PRODUCT, $variation->product_id, ['public' => true]);
        $this->assertNotNull($service->get(CatalogVisibility::PRODUCT, $variation->product_id));

        $service->set(CatalogVisibility::PRODUCT, $variation->product_id, null);
        $this->assertNull($service->get(CatalogVisibility::PRODUCT, $variation->product_id));
        $this->guest()->getJson($this->url($variation))->assertOk();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Vis Admin';
        $admin->email = 'vis_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    public function test_the_product_editor_saves_visibility_and_ignores_another_products_variation(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation();
        $foreign = $this->createVariation();
        $prefix = '/' . config('hellotree.cms_route_prefix') . '/products/' . $variation->product_id;

        $this->actingAs($this->admin(), 'admin')->put($prefix . '/visibility', [
            'audience' => [
                'product' => ['mode' => 'only', 'public' => '1', 'types' => [$shop->id]],
                'variation' => [
                    $variation->id => ['mode' => 'only', 'types' => [$shop->id]],
                    $foreign->id => ['mode' => 'only', 'types' => [$shop->id]],
                ],
            ],
        ])->assertSessionHasNoErrors();

        $service = app(CatalogVisibility::class);
        $this->assertSame(['public' => true, 'types' => [$shop->id]], $service->get(CatalogVisibility::PRODUCT, $variation->product_id));
        $this->assertSame(['public' => false, 'types' => [$shop->id]], $service->get(CatalogVisibility::VARIATION, $variation->id));
        $this->assertNull($service->get(CatalogVisibility::VARIATION, $foreign->id), 'another product\'s variation is never writable here');

        $this->actingAs($this->admin(), 'admin')->put($prefix . '/visibility', [
            'audience' => ['product' => ['mode' => 'everyone'], 'variation' => [$variation->id => ['mode' => 'everyone']]],
        ])->assertSessionHasNoErrors();

        $this->assertNull($service->get(CatalogVisibility::PRODUCT, $variation->product_id));
        $this->assertNull($service->get(CatalogVisibility::VARIATION, $variation->id));
    }

    public function test_choosing_only_without_choosing_anyone_is_refused(): void
    {
        $variation = $this->createVariation();
        $prefix = '/' . config('hellotree.cms_route_prefix') . '/products/' . $variation->product_id;

        $this->actingAs($this->admin(), 'admin')->put($prefix . '/visibility', [
            'audience' => ['product' => ['mode' => 'only']],
        ])->assertSessionHasErrors('audience');

        $this->assertNull(app(CatalogVisibility::class)->get(CatalogVisibility::PRODUCT, $variation->product_id));
    }

    public function test_the_product_editor_renders_the_visibility_card(): void
    {
        $shop = $this->userType();
        $variation = $this->createVariation();
        $this->restrict(CatalogVisibility::PRODUCT, $variation->product_id, ['types' => [$shop->id]]);

        $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/products/' . $variation->product_id . '/edit')
            ->assertOk()
            ->assertSee('Who can see this')
            ->assertSee('Shop ' . $shop->id);
    }
}
