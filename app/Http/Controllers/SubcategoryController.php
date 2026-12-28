<?php

namespace App\Http\Controllers;

use App\Category;
use App\Product;
use App\Services\Catalog\CatalogAudience;
use App\Services\Catalog\FromPrice;
use App\Subcategory;
use Illuminate\Http\Request;

class SubcategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * A subcategory flagged `show_products_in_category` is not a storefront
     * level: it is left out of `subcategories` and its products are returned
     * under `products`, to be listed on the category page itself.
     *
     * A subcategory with nothing this viewer can buy is left out too: it opened onto an
     * empty page. Its own URL still answers.
     */
    public function index($locale, $slug)
    {
        $category = Category::where('slug', $slug)->firstOrFail();

        $audience = CatalogAudience::fromRequest(request());

        $subcategories = Subcategory::where('is_active', 1)
            ->where('category_id', $category->id)
            ->whereIn('id', Product::listableFor($audience)->select('subcategory_id'))
            ->shownAsLevel()
            ->with('translations')
            ->orderBy('ht_pos')
            ->get();

        $products = Product::listableFor($audience)
            ->whereHas('subcategory', function ($query) use ($category) {
                $query->where('is_active', 1)
                    ->where('category_id', $category->id)
                    ->where('show_products_in_category', 1);
            })
            ->with(Product::textRelations())
            ->orderBy('ht_pos')
            ->get();

        FromPrice::attach($products, $audience);

        return response()->json([
            'subcategories' => $subcategories,
            'products' => $products,
            'category' => $category->title
        ]);
    }
}
