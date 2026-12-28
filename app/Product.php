<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

use Astrotomic\Translatable\Contracts\Translatable as TranslatableContract;
use Astrotomic\Translatable\Translatable;

class Product extends Model  implements TranslatableContract
{
    use Translatable;

    protected $table = 'products';

    protected $guarded = ['id'];

    protected $hidden = ['translations'];

    public $translatedAttributes = ["name", "description"];

    protected static function booted()
    {
        static::addGlobalScope('cms_draft_flag', function (Builder $builder) {
            $builder->where('products.cms_draft_flag', '!=', 1);
        });
    }
    public function subcategory()
    {
        return $this->belongsTo('App\Subcategory');
    }
    public function related_products()
    {
        return $this->belongsToMany('App\Product', 'related_product_product', 'product_id', 'other_product_id')->orderBy('related_product_product.ht_pos');
    }
    public function product_type()
    {
        return $this->belongsTo('App\ProductType');
    }

    /* Start custom functions */

    // Everything below the marker survives a hellotree CMS page-schema save;
    // everything above it is regenerated from src/stubs/model.stub.
    //
    // Markup (profit %) is per VARIATION, not per product — see
    // ProductsVariation::effectiveProfitPercentage() and ProductsVariationObserver.

    use \App\Concerns\HasFullPath;
    use \App\Concerns\HidesExtraAttributes;
    use \App\Concerns\AppendsToCmsOrder;

    /**
     * The texts a serialised product reads (its own, its subcategory's and its category's), for
     * with(). A list that leaves them out runs one query per row for each.
     */
    public static function textRelations(string $prefix = ''): array
    {
        return [
            $prefix . 'translations',
            $prefix . 'subcategory.translations',
            $prefix . 'subcategory.category.translations',
        ];
    }

    /**
     * `supplier_status` values. NULL means "not supplier-managed" (a platform
     * product) and is treated the same as AVAILABLE by sellable().
     *
     * See SupplierCatalogSync's class docblock for the full ownership model:
     * `is_active` is admin-owned (never written by the sync past creation);
     * `supplier_status` is sync-owned (never written by the CMS — read-only
     * field); "sellable" is derived from both at read time and stored nowhere.
     */
    /** product_type ids the code branches on (ids are hardcoded in reference-data.sql). */
    public const TYPE_USER_ID = 1;
    public const TYPE_CODE = 2;
    public const TYPE_PHONE = 3;
    public const TYPE_COIN = 4;
    // Social Media Service: a link + a typed quantity, priced per unit_amount
    // (1,000) units — Perfect Panel `Default` services (1xpanel).
    public const TYPE_SOCIAL = 5;

    public const SUPPLIER_AVAILABLE = 'available';
    public const SUPPLIER_OUT_OF_STOCK = 'out_of_stock';
    public const SUPPLIER_WITHDRAWN = 'withdrawn';

    /**
     * Merged into the regenerated `$hidden = ['translations']`. Keeps supplier
     * linkage out of public API responses. `supplier_status` is
     * an internal sync signal, not something the storefront needs — filtering
     * on it happens server-side via sellable(), so it stays hidden too.
     */
    protected $extraHidden = [
        'external_source',
        'external_id',
        'supplier_status',
    ];

    /**
     * A product the storefront may show: the admin has switched it on AND (it
     * isn't supplier-managed OR the supplier currently has it in stock).
     *
     * This is the ONE place "can we sell this" is decided for products — every
     * public listing/search/detail query should use this instead of a bare
     * `is_active` check, so admin intent and supplier stock combine the same
     * way everywhere.
     */
    public function scopeSellable($query)
    {
        return $query->where('is_active', 1)
            ->where(function ($q) {
                $q->whereNull('supplier_status')
                    ->orWhere('supplier_status', self::SUPPLIER_AVAILABLE);
            });
    }

    /**
     * A product that belongs in a storefront LISTING: sellable() AND at least one of
     * its variations could be bought. Without the second half a product the admin had
     * created but not yet given any variation showed "Buy Now" in every list and
     * opened onto an empty "Coming Soon" page.
     *
     * The variation conditions are inlined rather than calling
     * ProductsVariation::sellable(), which itself does whereHas('product', sellable) —
     * the product half is already applied here.
     *
     * Listings only. The single-product route keeps using sellable(), so a direct link
     * to an empty product still renders its own "Coming Soon" state.
     */
    public function scopeListable($query)
    {
        return $query->sellable()->whereHas('variations', function ($q) {
            $q->where('is_active', 1)
                ->where(function ($inner) {
                    $inner->whereNull('supplier_status')
                        ->orWhere('supplier_status', self::SUPPLIER_AVAILABLE);
                });
        });
    }

    /**
     * Products this audience may see. A product with no `product_visibility` row is visible
     * to everyone; a row restricts it to its allow-list (see the migration). One NOT EXISTS
     * over primary keys, so it adds no join and no duplicates.
     */
    public function scopeVisibleTo($query, \App\Services\Catalog\CatalogAudience $audience)
    {
        return $query->whereNotExists(function ($q) use ($audience) {
            $q->selectRaw('1')
                ->from('product_visibility as pv')
                ->whereColumn('pv.product_id', $this->getTable() . '.id');

            if ($audience->isGuest()) {
                $q->where('pv.public', 0);
            } else {
                $q->whereNotExists(function ($allowed) use ($audience) {
                    $allowed->selectRaw('1')
                        ->from('product_visibility_user_types as pvut')
                        ->whereColumn('pvut.product_id', 'pv.product_id')
                        ->where('pvut.user_types_id', $audience->userTypeId);
                });
            }
        });
    }

    /**
     * listable() for a given viewer: sellable, visible to them, and with at least one
     * variation THEY could buy. Without the last part a product whose only in-stock
     * variations are hidden from this viewer would still be listed, opening onto nothing.
     */
    public function scopeListableFor($query, \App\Services\Catalog\CatalogAudience $audience)
    {
        return $query->sellable()->visibleTo($audience)->whereHas('variations', function ($q) use ($audience) {
            $q->where('is_active', 1)
                ->where(function ($inner) {
                    $inner->whereNull('supplier_status')
                        ->orWhere('supplier_status', self::SUPPLIER_AVAILABLE);
                })
                ->visibleToVariation($audience);
        });
    }

    public function variations()
    {
        return $this->hasMany(ProductsVariation::class, 'product_id');
    }

    public $with = ['subcategory.category'];

    public $appends = ['full_path'];

    protected $casts = [
        'manual_subcategory' => 'boolean',
    ];

    /**
     * Guards SupplierCatalogSync's own placement writes so ProductObserver doesn't
     * mistake the sync moving a product for an admin moving it and lock the row.
     */
    private static bool $applyingSystemPlacement = false;

    public static function applyingSystemPlacement(callable $callback)
    {
        $previous = self::$applyingSystemPlacement;
        self::$applyingSystemPlacement = true;
        try {
            return $callback();
        } finally {
            self::$applyingSystemPlacement = $previous;
        }
    }

    public static function isApplyingSystemPlacement(): bool
    {
        return self::$applyingSystemPlacement;
    }

    /* End custom functions */
}
