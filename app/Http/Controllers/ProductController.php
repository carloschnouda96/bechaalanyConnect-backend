<?php

namespace App\Http\Controllers;

use App\Category;
use App\Product;
use App\Services\Catalog\CatalogAudience;
use App\Services\Catalog\FromPrice;
use App\Services\Orders\AmountPricing;
use App\ProductsVariation;
use App\Subcategory;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index($locale, $category_slug, $subcategory_slug)
    {
        $audience = CatalogAudience::fromRequest(request());

        $category = Category::where('slug', $category_slug)->firstOrFail();
        $subcategory = Subcategory::where('slug', $subcategory_slug)
            ->where('category_id', $category->id)
            ->firstOrFail();

        $products = Product::listableFor($audience)->whereHas('subcategory', function ($query) use ($subcategory_slug, $category_slug) {
            $query->whereHas('category', function ($q2) use ($category_slug) {
                $q2->where('slug', $category_slug);
            });
            $query->where('slug', $subcategory_slug);
        })->with(Product::textRelations())->orderBy('ht_pos')->get();

        FromPrice::attach($products, $audience);

        return response()->json([
            'products' => $products,
            'subcategory' => $subcategory->title,
            // A hidden level (see SubcategoryController): the storefront redirects
            // this page to the category page, where these products are listed.
            'show_products_in_category' => (bool) $subcategory->show_products_in_category,
            'category' => $category->title
        ]);
    }

    public function SingleProduct($locale, $category_slug, $subcategory_slug, $slug)
    {
        $audience = CatalogAudience::fromRequest(request());

        $category = Category::where('slug', $category_slug)->firstOrFail();
        $subcategory = Subcategory::where('slug', $subcategory_slug)
            ->where('category_id', $category->id)
            ->firstOrFail();

        // A product or variation an admin has hidden from this viewer is a 404 / absent,
        // exactly like one that is out of stock. Only the viewer's own tier prices ship.
        $product_variations = ProductsVariation::sellable()
            ->visibleTo($audience)
            ->with(ProductsVariation::ownTierPrices($audience) + ['translations', ...Product::textRelations('product.')])
            ->whereHas('product', function ($query) use ($slug) {
                $query->where('slug', $slug);
            })
            ->orderBy('ht_pos')
            ->get()
            ->each(function (ProductsVariation $variation) use ($audience) {
                // "Type any amount" rows carry the viewer's own prices, for the live total.
                if ($prices = AmountPricing::priceTable($variation, $audience)) {
                    $variation->setAttribute('amount_prices', $prices);
                }
            });
        $product = Product::sellable()->visibleTo($audience)->where('slug', $slug)
            ->with(['related_products' => fn ($query) => $query->listableFor($audience)->with(Product::textRelations())])
            ->with('product_type')
            ->firstOrFail();

        FromPrice::attach($product->related_products, $audience);

        // Visible product, but every variation that is on sale is hidden from this viewer:
        // answering with an empty "Coming soon" page would reveal that it exists.
        if ($product_variations->isEmpty()
            && ProductsVariation::sellable()->whereHas('product', fn ($q) => $q->where('slug', $slug))->exists()) {
            abort(404);
        }

        return response()->json([
            'product_variations' => $product_variations,
            'product' => $product,
            'subcategory' => $subcategory->title,
            // Lets the product page drop the hidden subcategory from its breadcrumb.
            'show_products_in_category' => (bool) $subcategory->show_products_in_category,
            'category' => $category->title
        ]);
    }
}
