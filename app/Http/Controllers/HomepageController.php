<?php

namespace App\Http\Controllers;

use App\BannerSwiper;
use App\HomepageSetting;
use App\Product;
use App\Services\Catalog\CatalogAudience;
use App\Services\Catalog\FromPrice;
use App\SeoPage;

class HomepageController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $bannerSwiper = BannerSwiper::orderBy('ht_pos')->get();
        $audience = CatalogAudience::fromRequest(request());
        // Same rules as every other listing. Set here and not on the relation: a CMS page save
        // rewrites that part of the model, and the CMS picker must keep showing every choice.
        $homepageSettings = HomepageSetting::with(['featured_products' => fn ($query) => $query->listableFor($audience)->with(Product::textRelations())])->first();
        // Chosen and ordered in the CMS (Homepage Settings → Homepage categories).
        $categories = $homepageSettings
            ? $homepageSettings->homepage_categories()->where('categories.is_active', 1)->with('translations')->get()->makeHidden('pivot')
            : collect();
        $latest_products = Product::orderBy('created_at', 'desc')->listableFor($audience)->with(Product::textRelations())->take(4)->get();

        FromPrice::attach($homepageSettings?->featured_products ?? collect(), $audience);
        FromPrice::attach($latest_products, $audience);

        $seo = SeoPage::where('slug', 'home')->first();

        return response()->json([
            'bannerSwiper' => $bannerSwiper,
            'homepageSettings' => $homepageSettings,
            'categories' => $categories,
            'latest_products' => $latest_products,
            'seo' => $seo
        ]);
    }
}
