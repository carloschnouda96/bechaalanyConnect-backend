<?php

namespace Tests\Feature\Catalog;

use App\HomepageSetting;
use App\Models\User;
use App\Product;
use App\Services\Catalog\CatalogVisibility;
use App\UserType;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** The products staff feature on the home page follow the same rules as every other listing. */
class FeaturedProductsTest extends TestCase
{
    use CreatesCatalog;

    /** @param array<int, Product> $products in the order staff put them */
    private function feature(array $products): void
    {
        $settings = HomepageSetting::without('featured_products')->first() ?? HomepageSetting::create([]);
        DB::table('featured_product_homepage_setting')->where('homepage_setting_id', $settings->id)->delete();
        foreach (array_values($products) as $i => $product) {
            DB::table('featured_product_homepage_setting')->insert([
                'homepage_setting_id' => $settings->id, 'product_id' => $product->id, 'ht_pos' => $i + 1,
            ]);
        }
    }

    private function product(?string $supplierStatus = null): Product
    {
        return $this->createVariation(5, 2, true, $supplierStatus)->product;
    }

    /** @return array<int, int> */
    private function featuredFor(?User $user = null): array
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        if ($user) {
            $this->withToken($user->createToken('t')->plainTextToken);
        }

        return collect($this->getJson('/api/en/home')->assertOk()->json('homepageSettings.featured_products'))->pluck('id')->all();
    }

    private function customer(?UserType $type = null): User
    {
        return User::create([
            'username' => 'feat_' . uniqid(), 'email' => 'feat_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'),
            'email_verified' => 1, 'credits_balance' => 0, 'total_purchases' => 0, 'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED, 'user_types_id' => $type?->id,
        ]);
    }

    public function test_a_restricted_product_is_featured_only_for_the_customers_who_may_see_it(): void
    {
        $shop = UserType::create(['slug' => 'feat-' . uniqid()]);
        $other = UserType::create(['slug' => 'feat-' . uniqid()]);
        $open = $this->product();
        $restricted = $this->product();
        app(CatalogVisibility::class)->set(CatalogVisibility::PRODUCT, $restricted->id, ['types' => [$shop->id]]);
        $this->feature([$restricted, $open]);

        $this->assertSame([$open->id], $this->featuredFor());
        $this->assertSame([$open->id], $this->featuredFor($this->customer($other)));
        $this->assertSame([$restricted->id, $open->id], $this->featuredFor($this->customer($shop)));
    }

    public function test_a_product_that_cannot_be_bought_is_not_featured(): void
    {
        $available = $this->product(Product::SUPPLIER_AVAILABLE);
        $soldOut = $this->product(Product::SUPPLIER_OUT_OF_STOCK);
        $empty = $this->product();
        $empty->variations()->update(['is_active' => 0]);
        $this->feature([$soldOut, $empty, $available]);

        $this->assertSame([$available->id], $this->featuredFor());
    }

    /** The home page shows four: a hidden one gives its place to the next, in the order staff chose. */
    public function test_a_hidden_product_does_not_use_up_a_place(): void
    {
        $products = [$this->product(Product::SUPPLIER_OUT_OF_STOCK)];
        for ($i = 0; $i < 5; $i++) {
            $products[] = $this->product();
        }
        $this->feature($products);

        $this->assertSame(array_map(fn ($p) => $p->id, array_slice($products, 1, 4)), $this->featuredFor());
    }
}
