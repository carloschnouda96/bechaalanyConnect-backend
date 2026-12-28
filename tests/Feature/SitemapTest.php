<?php

namespace Tests\Feature;

use App\Models\User;
use App\Product;
use App\ProductsVariation;
use App\Services\Catalog\CatalogVisibility;
use App\UserType;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * GET /api/sitemap feeds the storefront's sitemap.xml: exactly the catalog addresses a
 * visitor who is not signed in can open, and none that redirects.
 */
class SitemapTest extends TestCase
{
    use CreatesCatalog;

    private function pathOf(ProductsVariation $variation): string
    {
        $product = $variation->product()->first();

        return $product->subcategory->category->slug . '/' . $product->subcategory->slug . '/' . $product->slug;
    }

    /** A second product for sale next to this one, so its subcategory is a page of its own. */
    private function sibling(ProductsVariation $variation): Product
    {
        $product = $variation->product()->first()->replicate();
        $product->slug = 'sib-' . uniqid();
        $product->save();
        ProductsVariation::create(['slug' => 'v-' . uniqid(), 'product_id' => $product->id, 'price' => 5, 'is_active' => 1]);

        return $product;
    }

    private function paths(array $headers = []): array
    {
        return $this->getJson('/api/sitemap', $headers)->assertOk()->json('paths');
    }

    public function test_it_lists_what_a_guest_can_open(): void
    {
        $variation = $this->createVariation();
        $this->sibling($variation);
        [$category, $subcategory] = explode('/', $this->pathOf($variation));

        $paths = $this->paths();

        $this->assertContains($category, $paths);
        $this->assertContains("$category/$subcategory", $paths);
        $this->assertContains($this->pathOf($variation), $paths);
        $this->assertSame($paths, array_values(array_unique($paths)));
        $this->getJson('/api/en/categories/' . $this->pathOf($variation))->assertOk();
    }

    public function test_what_is_not_for_sale_or_restricted_is_left_out_whoever_asks(): void
    {
        $off = $this->createVariation(active: false);
        $soldOut = $this->createVariation(supplierStatus: Product::SUPPLIER_OUT_OF_STOCK);
        $restricted = $this->createVariation();
        $type = UserType::create(['slug' => 'map-' . uniqid()]);
        app(CatalogVisibility::class)->set('product', $restricted->product_id, ['public' => false, 'types' => [$type->id]]);
        $user = User::create(['username' => 'map_' . uniqid(), 'email' => uniqid() . '@example.test', 'password' => bcrypt('x')]);
        $user->forceFill(['user_types_id' => $type->id])->save();

        // Asked with the token of a customer who may see it: the list is public all the same.
        $paths = $this->paths(['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken]);

        foreach ([$off, $soldOut, $restricted] as $variation) {
            $this->assertNotContains($this->pathOf($variation), $paths);
        }
        $this->assertStringNotContainsString($restricted->product()->first()->slug, json_encode($paths));
    }

    public function test_addresses_that_redirect_or_hold_nothing_are_left_out(): void
    {
        $only = $this->createVariation();
        [$category, $subcategory] = explode('/', $this->pathOf($only));
        $hidden = $this->createVariation();
        $this->sibling($hidden);
        $hidden->product()->first()->subcategory->update(['show_products_in_category' => 1]);
        [$hiddenCategory, $hiddenSubcategory] = explode('/', $this->pathOf($hidden));

        $paths = $this->paths();

        // One product: the subcategory page redirects to it. A hidden level redirects to its category.
        $this->assertNotContains("$category/$subcategory", $paths);
        $this->assertNotContains("$hiddenCategory/$hiddenSubcategory", $paths);
        $this->assertContains($this->pathOf($only), $paths);
        $this->assertContains($this->pathOf($hidden), $paths);
    }

    public function test_a_switched_off_category_keeps_its_products(): void
    {
        $variation = $this->createVariation();
        $this->sibling($variation);
        $variation->product()->first()->subcategory->category->update(['is_active' => 0]);
        [$category] = explode('/', $this->pathOf($variation));

        $paths = $this->paths();

        $this->assertNotContains($category, $paths);
        $this->assertContains($this->pathOf($variation), $paths);
    }
}
