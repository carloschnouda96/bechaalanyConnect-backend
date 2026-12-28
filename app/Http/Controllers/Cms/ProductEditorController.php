<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Product;
use App\ProductsVariation;
use App\Services\Catalog\CatalogVisibility;
use App\Services\Cms\CatalogCsv;
use App\Services\Cms\VariationPricing;
use App\Support\CmsRecordVersion;
use App\Support\CmsSlug;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The product page as the one place a product is set up: its own fields (the vendor
 * form, reordered by pages/products/form.blade.php), plus a Variations card listing
 * every variation with its Public and per-user-type prices, and a quick-add row.
 *
 * Before this, adding one hand-made product took three pages that did not link to one
 * another: Products, then Products Variations (once per amount, picking the parent from
 * a list of every product), then the Price matrix for tier prices.
 *
 * Every price written here goes through VariationPricing — the same service as the
 * Price matrix — so the two screens cannot disagree.
 */
class ProductEditorController extends Controller
{
    public function __construct(
        private CmsPageController $cms,
        private VariationPricing $pricing,
        private CatalogVisibility $visibility
    ) {
    }

    /** The vendor edit page, plus what the Variations card needs. */
    public function edit($id)
    {
        $view = $this->cms->edit($id, 'products');

        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);
        $locale = app()->getLocale();

        $variations = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->with(['translations', 'priceVariations'])
            ->where('product_id', $product->id)
            ->orderBy('ht_pos')
            ->orderBy('id')
            ->get();

        $rows = $variations->map(fn (ProductsVariation $variation) => [
            'id' => $variation->id,
            'name' => optional($variation->translate($locale))->name ?: $variation->slug,
            'is_active' => (bool) $variation->is_active,
            'draft' => (int) $variation->cms_draft_flag === 1,
            'supplier_status' => $variation->supplier_status,
            // Moved here by staff from its own supplier product (Send back undoes it).
            'locked' => (bool) $variation->manual_product,
            // Only worth a badge on an admin product a supplier category is mapped
            // into; on an imported product every row is the supplier's anyway.
            'source' => filled($product->external_source) || !$variation->external_id
                ? null
                : $variation->external_source,
            'cost' => VariationPricing::costOf($variation),
            'is_amount' => \App\Services\Orders\AmountPricing::spec($variation) !== null,
            'cells' => $this->pricing->cells($variation),
        ]);

        $userTypes = $this->pricing->userTypes();
        $variationIds = $variations->pluck('id')->map(fn ($v) => (int) $v)->all();

        return $view->with('editor', [
            'product' => $product,
            'rows' => $rows,
            // Who may see this product and each of its variations (null = everyone).
            'visibility' => [
                'product' => $this->visibility->get(CatalogVisibility::PRODUCT, (int) $product->id),
                'variations' => $this->visibility->many(CatalogVisibility::VARIATION, $variationIds),
                'type_names' => collect($userTypes)->pluck('title', 'id')->all(),
            ],
            'user_types' => $this->pricing->userTypes(),
            'default_profit' => $this->pricing->defaultProfit(),
            'locales' => CatalogCsv::locales(),
            // What the storefront listings check (Product::scopeListable) — the reason a
            // product can be switched on and still not appear anywhere.
            'for_sale' => Product::withoutGlobalScope('cms_draft_flag')->listable()->whereKey($product->id)->exists(),
        ]);
    }

    /**
     * The vendor create, but landing on the new product's edit page instead of the
     * product list — the next thing to do with a new product is give it variations.
     */
    public function store(Request $request)
    {
        if ($request->filled('slug')) {
            $request->merge(['slug' => CmsSlug::free('products', (string) $request->input('slug'))]);
        }

        $before = (int) Product::withoutGlobalScope('cms_draft_flag')->max('id');

        $redirect = $this->cms->store($request, 'products');

        if (!is_string($redirect)) {
            return $redirect;
        }

        $created = Product::withoutGlobalScope('cms_draft_flag')
            ->where('id', '>', $before)
            ->orderBy('id')
            ->first();

        if (!$created) {
            return $redirect;
        }

        $request->session()->flash('success', 'Product created. Now add its variations (amounts) below.');

        return url(config('hellotree.cms_route_prefix') . '/products/' . $created->id . '/edit#variations');
    }

    /** The vendor save, refused when the product changed after the form was opened. */
    public function update(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $product = Product::withoutGlobalScope('cms_draft_flag')->whereKey($id)->lockForUpdate()->firstOrFail();

            if (CmsRecordVersion::isStale($request->input(CmsRecordVersion::FIELD), $product)) {
                throw ValidationException::withMessages([CmsRecordVersion::FIELD => [CmsRecordVersion::MESSAGE]]);
            }

            $request->merge(['slug' => $request->filled('slug')
                ? CmsSlug::free('products', (string) $request->input('slug'), (int) $product->id)
                : $product->slug]);

            return $this->cms->update($request, $id, 'products');
        });
    }

    /**
     * Quick-add one variation from the product page: its name, its cost and a price.
     * Description and image are on the full variation form.
     *
     * Cost is required, as on the variation form (the vendor schema marks cost_price
     * NOT nullable): it is what profit reporting and a profit % are computed from.
     *
     * Supplier products are refused: their variations are created and matched by the
     * catalog sync, and a hand-made one would be sold but never fulfilled.
     */
    public function addVariation(Request $request, $id)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);

        if (filled($product->external_source)) {
            return $this->backToVariations($product)->withErrors([
                'quick_add' => "This product is imported from {$product->external_source}; its variations come from the supplier sync.",
            ]);
        }

        $locales = CatalogCsv::locales();
        $primary = $locales[0];

        $data = $request->validate([
            "name.{$primary}" => ['required', 'string', 'max:191'],
            'name.*' => ['nullable', 'string', 'max:191'],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'pricing_mode' => ['required', Rule::in(['fixed', 'price', 'percent'])],
            'pricing_value' => ['required', 'numeric', 'min:-100', 'max:1000000'],
        ], [
            "name.{$primary}.required" => 'Give the variation a name (e.g. "100 UC").',
            'pricing_value.required' => 'Enter a price or a profit %.',
            'cost_price.required' => 'Enter what one unit costs you.',
        ]);

        $cost = (float) $data['cost_price'];
        $value = (float) $data['pricing_value'];

        // The same limits as the price grid and the variation form.
        $errors = $this->pricing->validate(collect([
            ['column' => VariationPricing::PUBLIC, 'mode' => $data['pricing_mode'], 'value' => $value],
        ]));

        if ($errors) {
            return $this->backToVariations($product)->withInput()->withErrors(['quick_add' => $errors[0]]);
        }

        $name = $data['name'][$primary];

        DB::transaction(function () use ($product, $data, $locales, $name, $cost, $value) {
            $variation = new ProductsVariation();
            $variation->product_id = $product->id;
            $variation->slug = $this->uniqueSlug($product->slug . '-' . $name);
            $variation->is_active = 1;
            $variation->cms_draft_flag = 0;
            $variation->ht_pos = ProductsVariation::nextHtPos();
            $variation->cost_price = $cost;

            // Same end state VariationPricing::applyPublic() leaves: a fixed price is
            // locked (manual_price); a % is stored and ProductsVariationObserver::creating
            // derives the price from cost.
            // 'price' = the admin typed the selling price: store the % that yields it
            // (cost is required here and 0 is refused below, so there is always one).
            $typedAsPercent = $data['pricing_mode'] === 'price' && $cost > 0
                ? VariationPricing::exactPercentFor($value, $cost)
                : null;

            if ($typedAsPercent !== null) {
                $variation->profit_percentage = $typedAsPercent;
            } elseif (in_array($data['pricing_mode'], ['fixed', 'price'], true)) {
                $variation->price = $value;
                $variation->manual_price = true;
            } else {
                $variation->profit_percentage = $value;
            }

            // A missing translation would show an empty name on that storefront; the
            // primary-language name is a better fallback than nothing.
            foreach ($locales as $locale) {
                $variation->translateOrNew($locale)->name = filled($data['name'][$locale] ?? null)
                    ? $data['name'][$locale]
                    : $name;
            }

            $variation->save();
        });

        return $this->backToVariations($product)->with('success', "Variation \"{$name}\" added.");
    }

    /**
     * Save edited price cells from the product page. Only this product's variations are
     * touched, whatever ids the form carries.
     *
     * PUT under /products, so AdminMiddleware checks the Products `edit` right — anyone
     * who may edit a product may price it here.
     */
    public function prices(Request $request, $id)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);

        $request->validate(['changes' => ['required', 'string', 'max:200000']]);

        $changes = VariationPricing::changesFromJson($request->input('changes'));

        if ($changes->isEmpty()) {
            return $this->backToVariations($product)->withErrors(['changes' => 'Nothing to save — edit a price first.']);
        }

        if ($errors = $this->pricing->validate($changes)) {
            return $this->backToVariations($product)->withErrors($errors);
        }

        $result = $this->pricing->apply($changes, $product->id);

        return $this->backToVariations($product)
            ->with('success', "{$result['changed']} price(s) updated." . ($result['skipped'] ? ' ' . count($result['skipped']) . ' skipped.' : ''))
            ->with('price_matrix_skipped', $result['skipped']);
    }

    /**
     * Who may see this product and each of its variations. One form, one transaction per
     * subject, through CatalogVisibility. Only this product's own variation ids are accepted.
     *
     * PUT under /products: the Products `edit` right.
     */
    public function visibility(Request $request, $id)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);
        $ownIds = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('product_id', $product->id)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $request->validate([
            'audience' => ['required', 'array'],
            'audience.product' => ['nullable', 'array'],
            'audience.variation' => ['nullable', 'array'],
        ]);

        $subjects = [];
        if (is_array($request->input('audience.product'))) {
            $subjects[] = [CatalogVisibility::PRODUCT, (int) $product->id, $request->input('audience.product')];
        }
        foreach ((array) $request->input('audience.variation', []) as $variationId => $form) {
            if (!in_array((int) $variationId, $ownIds, true)) {
                continue; // another product's variation: never writable from this page
            }
            $subjects[] = [CatalogVisibility::VARIATION, (int) $variationId, (array) $form];
        }

        DB::transaction(function () use ($subjects) {
            foreach ($subjects as [$kind, $subjectId, $form]) {
                $only = ($form['mode'] ?? 'everyone') === 'only';
                $this->visibility->set($kind, $subjectId, $only ? [
                    'public' => !empty($form['public']),
                    'types' => (array) ($form['types'] ?? []),
                ] : null);
            }
        });

        return $this->backToVariations($product)->with('success', 'Visibility saved.');
    }

    /**
     * Supplier variations that "Add supplier plans" may move into this product: rows
     * still under their own supplier product (never one already gathered under
     * another admin product), of this product's type, matching the search. JSON for
     * the select2 on the Variations card.
     *
     * GET under /products: the Products `read` right.
     */
    public function attachableVariations(Request $request, $id)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);
        $term = trim((string) $request->query('q', ''));

        if (filled($product->external_source) || mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $locale = app()->getLocale();
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';

        $results = $this->attachableQuery($product)
            ->where(fn ($q) => $q->where('slug', 'like', $like)
                ->orWhereHas('translations', fn ($t) => $t->where('name', 'like', $like)))
            ->with(['translations', 'product' => fn ($q) => $q->withoutGlobalScope('cms_draft_flag')->with('translations')])
            ->orderBy('ht_pos')
            ->limit(50)
            ->get()
            ->map(function (ProductsVariation $variation) use ($locale) {
                $name = optional($variation->translate($locale))->name ?: $variation->slug;
                $from = optional(optional($variation->product)->translate($locale))->name;
                $status = $variation->supplier_status && $variation->supplier_status !== Product::SUPPLIER_AVAILABLE
                    ? ' · ' . str_replace('_', ' ', $variation->supplier_status)
                    : '';

                return [
                    'id' => $variation->id,
                    'text' => strip_tags($name) . ' (' . $variation->supplierSource() . ($from && $from !== $name ? ' · from "' . strip_tags($from) . '"' : '') . $status . ')',
                ];
            });

        return response()->json(['results' => $results->values()]);
    }

    /**
     * "Add supplier plans": move the picked supplier variations into this product,
     * e.g. every Swift "YouTube …" row into one "YouTube" product so the storefront
     * shows them as one plan dropdown. Each save goes through Eloquent, so
     * VariationPlacementObserver locks it here (manual_product) and the catalog sync
     * keeps its cost, price and stock current in place. All or nothing.
     *
     * PUT under /products: the Products `edit` right.
     */
    public function attachVariations(Request $request, $id)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);

        if (filled($product->external_source)) {
            return $this->backToVariations($product)->withErrors([
                'attach' => "This product is imported from {$product->external_source}. Supplier plans can only be gathered into a product you created.",
            ]);
        }

        $data = $request->validate([
            'variation_ids' => ['required', 'array', 'max:100'],
            'variation_ids.*' => ['integer'],
        ], ['variation_ids.required' => 'Pick at least one supplier plan to add.']);

        $variations = $this->attachableQuery($product)->whereIn('id', $data['variation_ids'])->get();

        if ($variations->count() !== count(array_unique($data['variation_ids']))) {
            return $this->backToVariations($product)->withErrors([
                'attach' => 'Some of the picked plans can no longer be added here (already moved, or a different product type). Search again.',
            ]);
        }

        try {
            DB::transaction(function () use ($variations, $product) {
                foreach ($variations as $variation) {
                    $variation->product_id = $product->id;
                    $variation->save();
                }
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->backToVariations($product)->withErrors(['attach' => collect($e->errors())->flatten()->first()]);
        }

        return $this->backToVariations($product)
            ->with('success', $variations->count() . ' supplier plan(s) added. Their cost and stock keep following the supplier.');
    }

    /**
     * "Send back": return a supplier variation gathered here to its own supplier
     * product. Moved straight back when that product still exists (the observer
     * clears the lock on a move home); otherwise the lock is cleared and the next
     * catalog sync rebuilds its product.
     *
     * PUT under /products: the Products `edit` right.
     */
    public function releaseVariation($id, $variation)
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->findOrFail($id);
        $row = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('product_id', $product->id)
            ->where('manual_product', 1)
            ->findOrFail($variation);

        $home = Product::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', $row->supplierSource())
            ->where('external_id', $row->external_id)
            ->first();

        if ($home) {
            $row->product_id = $home->id;
        } else {
            $row->manual_product = false;
        }
        $row->save();

        return $this->backToVariations($product)->with('success', $home
            ? 'Sent back to its own supplier product.'
            : 'Released. The next supplier sync (within the hour) returns it to its own product.');
    }

    /** Supplier variations still under their own supplier product, of this product's type. */
    private function attachableQuery(Product $product)
    {
        return ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->whereNotNull('external_id')
            ->where('product_id', '!=', $product->id)
            ->whereHas('product', fn ($q) => $q->withoutGlobalScope('cms_draft_flag')
                ->whereNotNull('external_source')
                ->where('product_type_id', $product->product_type_id));
    }

    private function backToVariations(Product $product)
    {
        return redirect(url(config('hellotree.cms_route_prefix') . '/products/' . $product->id . '/edit') . '#variations');
    }

    private function uniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'variation';
        $base = Str::limit($base, 180, '');
        $slug = $base;
        $n = 2;

        while (ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }
}
