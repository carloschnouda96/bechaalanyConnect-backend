<?php

namespace App\Http\Controllers;

use App\Category;
use App\Product;
use App\Services\Catalog\CatalogAudience;
use App\Subcategory;

class SitemapController extends Controller
{
    /** Two languages per path must stay under a sitemap file's 50,000 addresses. */
    private const MAX_PRODUCTS = 20000;

    /**
     * The catalog addresses for the storefront's sitemap.xml, as "category",
     * "category/subcategory" or "category/subcategory/product".
     *
     * Always the guest catalog, whoever asks: a restricted product must not be named to
     * search engines. A subcategory that redirects (one product, or a hidden level) or has
     * nothing in it is left out. A product under a switched-off category stays: it still sells.
     */
    public function __invoke()
    {
        $categories = Category::orderBy('id')->get(['id', 'slug', 'is_active'])->keyBy('id');
        $subcategories = Subcategory::orderBy('id')
            ->get(['id', 'slug', 'category_id', 'is_active', 'show_products_in_category'])->keyBy('id');
        $products = Product::listableFor(CatalogAudience::guest())->orderBy('id')
            ->limit(self::MAX_PRODUCTS)->toBase()->get(['slug', 'subcategory_id'])->groupBy('subcategory_id');

        $paths = collect();
        foreach ($products as $subcategoryId => $group) {
            $subcategory = $subcategories->get($subcategoryId);
            $category = $categories->get($subcategory?->category_id);
            if (! $category) {
                continue;
            }

            $base = "$category->slug/$subcategory->slug";
            if ($category->is_active) {
                $paths->push($category->slug);
                if ($subcategory->is_active && ! $subcategory->show_products_in_category && $group->count() > 1) {
                    $paths->push($base);
                }
            }
            $paths->push(...$group->map(fn ($product) => "$base/$product->slug"));
        }

        return response()->json(['paths' => $paths->unique()->values()]);
    }
}
