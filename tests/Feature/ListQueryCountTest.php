<?php

namespace Tests\Feature;

use App\ApiKey;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** A list costs the same number of queries with 2 rows as with 20. */
class ListQueryCountTest extends TestCase
{
    use CreatesCatalog;

    private function customer(): User
    {
        $user = User::create([
            'username' => 'lists_' . uniqid(),
            'email' => 'lists_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['api_enabled' => true])->save();

        return $user;
    }

    /** Orders of different products, so nothing is shared between two rows. */
    private function orders(User $user, int $count): void
    {
        while ($count-- > 0) {
            Order::create([
                'users_id' => $user->id, 'product_variation_id' => $this->createVariation()->id,
                'quantity' => 1, 'total_price' => 5, 'statuses_id' => 1, 'credits_applied_status' => 1,
            ]);
        }
    }

    private function queries(\Closure $request): array
    {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request()->assertOk();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    private function assertFlat(\Closure $request, \Closure $grow): void
    {
        $grow(2);
        $request();
        $few = $this->queries($request);
        $grow(18);
        $many = $this->queries($request);

        $extra = array_filter(array_count_values($many), fn ($n) => $n > 5);
        $this->assertSame(count($few), count($many), "Repeated once per row:\n" . json_encode($extra, JSON_PRETTY_PRINT));
    }

    public function test_order_history(): void
    {
        $user = $this->customer();
        $this->assertFlat(function () use ($user) {
            Sanctum::actingAs($user);

            return $this->getJson('/api/en/user/orders?limit=100');
        }, fn ($n) => $this->orders($user, $n));
    }

    public function test_profile_recent_orders(): void
    {
        $user = $this->customer();
        $this->assertFlat(function () use ($user) {
            Sanctum::actingAs($user->fresh());

            return $this->getJson('/api/en/user/profile');
        }, fn ($n) => $this->orders($user, $n));
    }

    public function test_reseller_orders(): void
    {
        $user = $this->customer();
        $key = ApiKey::issue($user, 't', null)[1];
        $this->assertFlat(
            fn () => $this->withHeader('Authorization', "Bearer {$key}")->getJson('/api/v1/orders?per_page=100'),
            fn ($n) => $this->orders($user, $n)
        );
    }

    public function test_reseller_products(): void
    {
        $key = ApiKey::issue($this->customer(), 't', null)[1];
        $this->assertFlat(
            fn () => $this->withHeader('Authorization', "Bearer {$key}")->getJson('/api/v1/products'),
            function ($n) {
                while ($n-- > 0) {
                    $this->createVariation();
                }
            }
        );
    }

    public function test_storefront_pages(): void
    {
        $product = $this->createVariation()->product()->first();
        $subcategory = $product->subcategory;
        $subcategory->forceFill(['show_products_in_category' => 1])->save();
        $category = $subcategory->category;

        // More products beside this one, more options in it, and more related products.
        $grow = function ($n) use ($product) {
            while ($n-- > 0) {
                $other = Product::create(['slug' => 'p-' . uniqid(), 'subcategory_id' => $product->subcategory_id, 'product_type_id' => 2, 'is_active' => 1]);
                DB::table('products_translations')->insert(['product_id' => $other->id, 'locale' => 'en', 'name' => 'Growing ' . $n]);
                ProductsVariation::create(['slug' => 'v-' . uniqid(), 'product_id' => $other->id, 'price' => 3, 'is_active' => 1]);
                ProductsVariation::create(['slug' => 'v-' . uniqid(), 'product_id' => $product->id, 'price' => 3, 'is_active' => 1]);
                DB::table('related_product_product')->insert(['product_id' => $product->id, 'other_product_id' => $other->id]);
            }
        };

        foreach ([
            "categories/{$category->slug}",
            "categories/{$category->slug}/{$subcategory->slug}",
            "categories/{$category->slug}/{$subcategory->slug}/{$product->slug}",
            'search?name=Growing&limit=50',
        ] as $path) {
            $this->assertFlat(fn () => $this->getJson('/api/en/' . $path), $grow);
        }
    }

    public function test_a_category_page_of_groups(): void
    {
        $category = $this->createVariation()->product->subcategory->category;

        $this->assertFlat(fn () => $this->getJson("/api/en/categories/{$category->slug}"), function ($n) use ($category) {
            while ($n-- > 0) {
                $this->createVariation()->product->subcategory->forceFill(['category_id' => $category->id])->save();
            }
        });
    }
}
