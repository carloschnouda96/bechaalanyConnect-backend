<?php

namespace App\Services\Suppliers;

use App\Category;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\Contracts\PartialCatalogAware;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Subcategory;
use App\SupplierCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imports any supplier's catalog into the local product tables and keeps prices
 * in sync. Supplier-agnostic: it speaks only the normalised SupplierProduct DTO
 * vocabulary produced by the connector's fetchCatalog(), so the same engine
 * drives Yassen, Swift, and any future supplier.
 *
 * OWNERSHIP — every column has exactly one writer
 * -------------------------------------------------
 * Two systems used to fight over `is_active`: the admin (CMS) and this sync
 * (hourly, driven by the supplier's own stock flag). Whoever wrote last won —
 * which in practice was always the sync, so an admin's "turn this back on"
 * never stuck. Layering an override flag on top (2026-09-16) only grew the
 * number of interacting switches without removing the underlying conflict.
 * The fix is one writer per column:
 *
 *   - `is_active` ("Active" in the CMS) is ADMIN-OWNED. This sync sets it
 *     ONCE, to 1, when a row is first created (see the "seed-once" comments
 *     on upsertProduct()/upsertVariation()) — and never again. Same rule for
 *     `product_type_id` and the translated name/description: an admin's edit
 *     is never reverted by a later sync.
 *   - `ht_pos` (the CMS drag-and-drop order) is ADMIN-OWNED too: a new row is
 *     appended at the end of the table-wide order (`nextHtPos()`), an existing
 *     position is never rewritten.
 *   - `supplier_status` (`Product::SUPPLIER_AVAILABLE` / `_OUT_OF_STOCK` /
 *     `_WITHDRAWN`, NULL = not supplier-managed) is SYNC-OWNED and read-only
 *     in the CMS. Written on every upsert from `$dto->available`, and set to
 *     WITHDRAWN by markWithdrawnProducts()/reconcileGroupedCategories() for a
 *     row the feed no longer lists at all.
 *   - Whether a row is shown on the storefront ("sellable") is DERIVED, never
 *     stored: `is_active = 1 AND (supplier_status IS NULL OR = AVAILABLE)` —
 *     see `Product::scopeSellable()` / `ProductsVariation::scopeSellable()`,
 *     used by every public listing/search/detail query and by
 *     `OrderController::saveOrder`. An out-of-stock row hides itself and
 *     un-hides itself on restock, with no admin action either way; a withdrawn
 *     row hides itself permanently regardless of `is_active`, because there is
 *     nothing left to fulfil an order against.
 *   - `products_variations.profit_percentage` is ADMIN-OWNED and never
 *     written by this sync; NULL falls back to Fixed Settings'
 *     `default_profit_percentage` (`ProductsVariation::effectiveProfitPercentage()`).
 *   - `products_variations.price` is SYNC-OWNED by default (`cost_price x
 *     the variation's profit%`, recomputed on every upsert) UNTIL an admin
 *     edits it directly, at which point `ProductsVariationObserver` sets
 *     `manual_price = 1` and it becomes ADMIN-OWNED — the sync then keeps
 *     `cost_price`/`external_price` current but never writes `price` again
 *     for that row. The sync guards its own saves with
 *     `ProductsVariation::applyingSystemPricing()` so the observer can tell
 *     a sync-driven price update apart from an admin one. Editing the
 *     variation's profit % releases the lock: the observer reprices from
 *     cost and clears `manual_price`.
 *
 * `products.import_excluded`'s only real job — "keep this off even though the
 * supplier offers it" — is simply `is_active = 0` under this model, so it (and
 * yesterday's override columns) were retired; see migration
 * `2026_09_17_000001_supplier_status_replaces_availability_flags`.
 *
 * Flow (per connector):
 *   1. Pull the normalised catalog.
 *   2. Discover supplier categories and upsert them into `supplier_categories`,
 *      preserving the admin's per-category `import_enabled` toggle.
 *   3. For every product in an enabled category: ensure a local
 *      Category → Subcategory exists, then upsert the Product + its single
 *      ProductsVariation. The supplier unit cost is stored as the variation
 *      `cost_price`/`external_price`; selling `price` = cost * (1 + profit%).
 *   4. A product/variation the feed no longer lists at all — withdrawn from
 *      the supplier's catalog, or its category's import was disabled — gets
 *      `supplier_status = WITHDRAWN`. Never deleted, so order history
 *      survives, and never `is_active`, per the ownership rule above.
 *
 * GROUPED CATEGORIES
 * ------------------
 * One product per supplier row is right for a catalog of independent services,
 * and wrong for a category that is really one product sold in several sizes —
 * usharez's quota bundles imported "5.5 GB" … "45 GB" as six separate storefront
 * products instead of six entries in one product's amount dropdown.
 *
 * Ticking `supplier_categories.group_as_single_product` switches step 3 to
 * maintaining ONE grouped product for the category, with every supplier row
 * attached to it as a variation (the storefront already renders one dropdown
 * entry per active variation). The flag is per category and defaults off, so
 * every existing category behaves exactly as before.
 *
 * Idempotent and safe to re-run, and safe to flip in either direction: a
 * variation is matched by (source, external_id) rather than by parent, so
 * turning grouping on or off MOVES the existing row instead of duplicating it —
 * which keeps its id, and with it every `orders.product_variation_id` pointing
 * at it.
 *
 * PLACEMENT
 * ---------
 * A product's `subcategory_id` follows its supplier category's mapping on every
 * run, until an admin moves the product somewhere else in the CMS. That sets
 * `products.manual_subcategory` (App\Observers\ProductObserver) and the sync
 * stops re-placing it, so a mixed supplier category can be split by brand.
 * Withdrawal and stock still apply: they match on external_source/external_id.
 *
 * The same holds one level down: a supplier VARIATION an admin moves onto a
 * product of their own (all of Swift's "YouTube …" rows as plans of one "YouTube"
 * product) sets `products_variations.manual_product`
 * (App\Observers\VariationPlacementObserver). upsertLockedVariation() then keeps
 * syncing it in place and stops maintaining its old per-row product, and
 * reconcileMappedVariations() withdraws it if the feed drops it.
 *
 * MAPPED CATEGORIES
 * -----------------
 * Setting `supplier_categories.product_id` imports every row of the category as
 * a variation of a product the ADMIN created (1xpanel "Instagram - Likes (USA)"
 * → their "Likes" product under Social Media › Instagram). Several supplier
 * categories may share one product. It takes precedence over grouping, and
 * Category/Subcategory are ignored — the product already has a place.
 *
 * The target product is entirely admin-owned: the sync never writes its name,
 * type, image, subcategory, is_active or supplier_status; it only attaches and
 * updates variations. `Product::scopeListable()` already hides it while none of
 * its variations is active and in stock. Because the parent has no
 * `external_source`, the supplier is recorded on the variation itself
 * (`products_variations.external_source`) — that is what
 * SupplierOrderFulfillment resolves the connector from. A target that belongs to
 * a supplier, or whose product type differs from the row's (the type decides
 * which recipient field the storefront collects), is refused and logged. A refused
 * row that was already on sale stays where it is and keeps syncing there.
 */
class SupplierCatalogSync
{
    /**
     * Coins per `price` for a supplier coin variation: the smallest power of 10 that
     * makes the unit cost at least $1, so rounding `price` to the cent costs at most
     * ~0.5% (Jawaker $0.000105/coin → 10,000 coins = $1.05 cost; SoulChill $0.00172
     * → 1,000 = $1.72). A per-coin price in decimal(12,2) would round to $0.00.
     */
    public static function coinPricingUnit(float $unitCost): int
    {
        if ($unitCost <= 0 || $unitCost >= 1) {
            return 1;
        }

        return (int) min(1000000, 10 ** (int) ceil(log10(1 / $unitCost) - 1e-9));
    }

    /**
     * Units per `price` for a Social Media Service: 1,000, the unit the panel
     * itself quotes — or more, for a service so cheap that its price per 1,000
     * would still round to a few cents (the coin rule above, floored at 1,000).
     */
    public static function socialPricingUnit(float $unitCost): int
    {
        return max(1000, self::coinPricingUnit($unitCost));
    }

    /**
     * Grouped products resolved during the current sync() call, keyed by
     * supplier_categories.id, so a category with 200 rows resolves its product once.
     *
     * @var array<int,Product>
     */
    private array $groupProducts = [];

    /**
     * external_id of this supplier's own products that hold a row refused in this run. Such a
     * row was not moved, so its product is neither retired nor left at an old price.
     *
     * @var string[]
     */
    private array $keptParents = [];

    /**
     * What the last sync() refused or could not import, one entry per row, so the admin
     * is told WHY and not only how many. Capped, because a bad mapping refuses every row.
     *
     * @var array<int,array{code:string,category:string,external_id:string,message:string,hint:string}>
     */
    private array $issues = [];

    private int $issuesDropped = 0;

    private const MAX_ISSUES = 50;

    /** @return array<int,array{code:string,category:string,external_id:string,message:string,hint:string}> */
    public function issues(): array
    {
        return $this->issues;
    }

    /** Issues beyond the cap that were counted but not kept. */
    public function issuesDropped(): int
    {
        return $this->issuesDropped;
    }

    private function recordIssue(\Throwable $e, string $category, string $externalId): void
    {
        $code = match (true) {
            $e instanceof SupplierRowRefused => $e->reason(),
            $e instanceof \Illuminate\Database\QueryException && ($e->errorInfo[1] ?? 0) === 1406 => 'db_too_long',
            $e instanceof \Illuminate\Database\QueryException && in_array((int) ($e->errorInfo[1] ?? 0), [1366, 1267], true) => 'db_charset',
            default => 'other',
        };

        if (count($this->issues) >= self::MAX_ISSUES) {
            $this->issuesDropped++;

            return;
        }

        $this->issues[] = [
            'code' => $code,
            'category' => $category,
            'external_id' => $externalId,
            'message' => mb_substr($e->getMessage(), 0, 300),
            'hint' => SupplierRowRefused::hint($code),
        ];
    }

    /**
     * @return array{categories:int,created:int,updated:int,price_changed:int,deactivated:int,skipped:int,errors:int}
     */
    public function sync(SupplierConnector $connector, bool $categoriesOnly = false): array
    {
        $source = $connector->key();
        $this->groupProducts = [];
        $this->keptParents = [];
        $this->issues = [];
        $this->issuesDropped = 0;
        $summary = [
            'categories' => 0, 'created' => 0, 'updated' => 0,
            'price_changed' => 0, 'deactivated' => 0, 'skipped' => 0, 'errors' => 0,
        ];

        /** @var SupplierProduct[] $products */
        $products = $connector->fetchCatalog();

        // A reply with no products is not a catalog. Suppliers answer HTTP 200 with an error
        // page, an error envelope or an empty list when they are down, and reading that as
        // "everything was withdrawn" took the whole supplier off sale until the next good
        // run. Connectors that build their catalog from several endpoints report what they
        // reached through PartialCatalogAware and are judged on that instead.
        if ($products === [] && !$connector instanceof PartialCatalogAware) {
            throw new SupplierApiException(sprintf(
                'The %s reply held no products, so nothing was imported or withdrawn. '
                . 'If the supplier really sells nothing now, switch its products off with Active.',
                $source
            ));
        }

        // 1 + 2. Discover & upsert supplier categories from the feed.
        $summary['categories'] = $this->discoverCategories($products, $source);

        if ($categoriesOnly) {
            return $summary;
        }

        $enabled = SupplierCategory::where('source', $source)
            ->where('import_enabled', true)
            ->with(['product' => fn ($q) => $q->withoutGlobalScope('cms_draft_flag')])
            ->get()
            ->keyBy('external_id');

        // A grouped product's type is seeded from the first row it receives. Coin rows go first,
        // so a category mixing fixed packages with a counter becomes a coin product (which
        // accepts both) instead of a type-1 product that must refuse the counter.
        $ordered = collect($products)
            ->sortBy(fn (SupplierProduct $dto) => $dto->productTypeId === Product::TYPE_COIN ? 0 : 1)
            ->values();

        foreach ($ordered as $dto) {
            $supplierCategory = $enabled->get($dto->categoryExternalId);

            if (!$supplierCategory) {
                $summary['skipped']++;
                continue;
            }

            try {
                $result = DB::transaction(fn () => $this->upsertProduct($dto, $supplierCategory, $source));
                $summary[$result['status']]++;
                if ($result['price_changed']) {
                    $summary['price_changed']++;
                }
            } catch (\Throwable $e) {
                $summary['errors']++;
                $this->recordIssue($e, (string) $supplierCategory->name, (string) $dto->externalId);
                Log::error('Supplier product sync failed', [
                    'source' => $source,
                    'external_id' => $dto->externalId,
                    'supplier_category_id' => $supplierCategory->id,
                    'code' => $e instanceof SupplierRowRefused ? $e->reason() : null,
                    'error' => $e->getMessage(),
                ]);

                // A grouped product created for this row was rolled back with it: the next
                // row must not attach to the copy still in memory.
                unset($this->groupProducts[$supplierCategory->id]);

                if ($e instanceof SupplierRowRefused) {
                    $this->syncRefusedRowInPlace($dto, $source);
                }
            }
        }

        // 4. Mark products/variations the feed no longer lists at all as withdrawn
        // (supplier_status only — never is_active, see the class docblock).
        // A multi-endpoint connector reports which slice of its catalog it could
        // actually reach, so an endpoint outage isn't read as a withdrawal.
        $scopes = $connector instanceof PartialCatalogAware ? $connector->catalogScopes() : null;
        $summary['deactivated'] = $this->markWithdrawnProducts($products, $enabled, $source, $scopes);

        // 5. Grouped categories keep their withdrawn rows as withdrawn variations
        // of the shared product rather than as withdrawn products.
        $summary['deactivated'] += $this->reconcileGroupedCategories($products, $enabled, $source, $scopes);

        // 6. Mapped categories' variations live under admin-made products, which no
        // product-level sweep ever visits.
        $summary['deactivated'] += $this->reconcileMappedVariations($products, $enabled, $source, $scopes);

        return $summary;
    }

    /**
     * A refused row stays under the product it already had, and on sale there. Its cost, price
     * and stock must still follow the feed, or it would sell at the figures of the day the
     * mapping was made. A row under an admin's product is not touched here
     * (reconcileMappedVariations keeps it), and a row never imported has nothing to keep.
     */
    private function syncRefusedRowInPlace(SupplierProduct $dto, string $source): void
    {
        $variation = $this->findVariation($dto->externalId, $source);
        $product = $variation
            ? Product::withoutGlobalScope('cms_draft_flag')->find($variation->product_id)
            : null;

        if (!$product || $product->external_source !== $source) {
            return;
        }

        $this->keptParents[] = (string) $product->external_id;

        try {
            DB::transaction(function () use ($product, $dto, $source, $variation) {
                $this->upsertVariation($product, $dto, $source, $variation);

                // A grouped product's status follows its variations (reconcileGroupedCategories).
                if ((string) $product->external_id === (string) $dto->externalId) {
                    $product->supplier_status = $dto->available ? Product::SUPPLIER_AVAILABLE : Product::SUPPLIER_OUT_OF_STOCK;
                    Product::applyingSystemPlacement(fn () => $product->save());
                }
            });
        } catch (\Throwable $e) {
            Log::error('A refused supplier row could not be kept up to date where it is', [
                'source' => $source,
                'external_id' => $dto->externalId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param SupplierProduct[] $products
     */
    private function discoverCategories(array $products, string $source): int
    {
        $seen = [];
        foreach ($products as $dto) {
            $externalId = $dto->categoryExternalId;
            if ($externalId === '' || isset($seen[$externalId])) {
                continue;
            }
            $seen[$externalId] = true;

            // Drafts included: the unique (source, external_id) index covers them, so a draft
            // missed here is inserted a second time and refused on every run.
            $existing = SupplierCategory::withoutGlobalScope('cms_draft_flag')
                ->where('source', $source)
                ->where('external_id', $externalId)
                ->first();

            $attributes = [
                'name' => $this->clampColumn($dto->categoryName ?: 'Category'),
                'image' => $dto->categoryImage,
            ];

            // One bad category (a name the column cannot store) must not stop the other
            // 500 from being discovered and the enabled ones from importing.
            try {
                if ($existing) {
                    // Never clobber the admin's import_enabled / mapping; only refresh metadata.
                    $existing->fill($attributes)->save();
                } else {
                    SupplierCategory::create(array_merge($attributes, [
                        'source' => $source,
                        'external_id' => $this->clampColumn($externalId),
                        'import_enabled' => false,
                        // Seeded once; the admin's tick on the CMS page wins afterwards.
                        'group_as_single_product' => (bool) config("services.{$source}.group_categories_by_default", false),
                        'cms_draft_flag' => 0,
                    ]));
                }
            } catch (\Throwable $e) {
                $this->recordIssue($e, (string) ($dto->categoryName ?: $externalId), 'category:' . $externalId);
                Log::error('Supplier category sync failed', [
                    'source' => $source,
                    'category' => $externalId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return count($seen);
    }

    /**
     * May a supplier row of type `$rowType` sit under a product of type `$productType`?
     *
     * Equal types, plus ONE direction: a plain player-id row (type 1, a fixed package such
     * as a Yassen `package`) under a Coin Recharge product (type 4). Both collect the same
     * recipient, and ProductsVariation::isCustomAmount() tells the storefront which rows are
     * fixed quotas and which are the counter. Never the reverse: a type-4 amount row under a
     * type-1 product is charged `price x quantity` instead of per unit, an overcharge of
     * `unit_amount` times. Types 3 and 5 stay strict.
     */
    public static function productAcceptsRow(int $productType, int $rowType): bool
    {
        return $productType === $rowType
            || ($productType === Product::TYPE_COIN && $rowType === Product::TYPE_USER_ID);
    }

    /** Synthetic product id for a grouped category. Never collides with a real supplier id. */
    public static function groupExternalId(SupplierCategory $supplierCategory): string
    {
        return 'group:' . $supplierCategory->external_id;
    }

    /**
     * @return array{status:string,price_changed:bool}
     */
    private function upsertProduct(SupplierProduct $dto, SupplierCategory $supplierCategory, string $source): array
    {
        $existing = $this->findVariation($dto->externalId, $source);

        // An admin moved this row onto a product of their own (manual_product):
        // it stays there whatever the category's mode, and no shell is kept for it.
        if ($existing && $existing->manual_product) {
            return $this->upsertLockedVariation($dto, $existing, $source);
        }

        if ($supplierCategory->product_id) {
            return $this->upsertMappedVariation($dto, $supplierCategory, $source, $existing);
        }

        if ($supplierCategory->group_as_single_product) {
            return $this->upsertGroupedVariation($dto, $supplierCategory, $source, $existing);
        }

        $externalId = $dto->externalId;
        $name = trim($dto->name) ?: 'Product'; // never the id: this becomes a public name and slug

        [$category, $subcategory] = $this->ensureLocalTree($supplierCategory, $source);

        $product = Product::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', $source)
            ->where('external_id', $externalId)
            ->first();

        $isNew = $product === null;
        if ($isNew) {
            $product = new Product();
            $product->external_source = $source;
            $product->external_id = $externalId;
            $product->slug = $this->uniqueSlug($name, $externalId, $source);
            // Seeded once, on create only. Most suppliers offer no per-product image
            // (Yassen exposes only a category image; Swift/1xpanel/usharez none at
            // all), so this is usually null and the storefront shows its placeholder
            // until an admin uploads one on the CMS products page.
            $product->image = $dto->image;
            // Admin-owned from here on (see class docblock's ownership table):
            // is_active, product_type_id and the translated name/description are
            // set once, at creation, and never written again by this sync.
            $product->is_active = 1;
            $product->product_type_id = $dto->productTypeId;
            // Appended to the admin's CMS order; never touched again.
            $product->ht_pos = Product::nextHtPos();
            $this->setTranslations($product, ['name' => $name, 'description' => '']);
        }

        // NOTE: $product->image is deliberately not touched on update — an admin's
        // CMS upload must survive every re-sync. See ensureLocalTree() for the same
        // rule applied to categories.
        // Sync-owned until an admin moves the product to another subcategory
        // (e.g. a "Canva" brand subcategory); ProductObserver then sets
        // manual_subcategory and the product stays where they put it.
        if (!$product->manual_subcategory) {
            $product->subcategory_id = $subcategory->id;
        }
        $product->supplier_status = $dto->available ? Product::SUPPLIER_AVAILABLE : Product::SUPPLIER_OUT_OF_STOCK;
        $product->cms_draft_flag = 0;
        Product::applyingSystemPlacement(fn () => $product->save());

        // Single variation per supplier product.
        $variation = $this->upsertVariation($product, $dto, $source, $existing);

        return [
            'status' => $isNew ? 'created' : 'updated',
            'price_changed' => $variation['price_changed'] && !$isNew,
        ];
    }

    /**
     * Grouped category: every supplier row becomes a variation of the one product
     * this category maintains, so the storefront renders them as entries in a
     * single amount dropdown instead of as separate products.
     *
     * "created" here counts new VARIATIONS, not new products — the product is
     * created once and the variations are the unit of work from then on.
     *
     * @return array{status:string,price_changed:bool}
     */
    private function upsertGroupedVariation(SupplierProduct $dto, SupplierCategory $supplierCategory, string $source, ?ProductsVariation $existing): array
    {
        [$category, $subcategory] = $this->ensureLocalTree($supplierCategory, $source);

        $product = $this->ensureGroupProduct($supplierCategory, $dto, $subcategory, $source);

        // The product type is seeded from the first row. A category that mixes kinds (for
        // example Perfect Panel "Package" and "Default" services) would otherwise attach
        // the minority rows anyway and price them with the wrong unit. Only a NEW row is
        // refused: one already attached keeps syncing (cost, stock, a held price) even if
        // an admin has since retyped the product, which is theirs to do.
        if (!$existing && !self::productAcceptsRow((int) $product->product_type_id, (int) $dto->productTypeId)) {
            throw new SupplierRowRefused(SupplierRowRefused::GROUP_TYPE_MISMATCH, sprintf(
                'Category "%s" mixes service kinds: row %s needs product type %d, but the grouped product is type %d.',
                $supplierCategory->name,
                $dto->externalId,
                (int) $dto->productTypeId,
                (int) $product->product_type_id
            ));
        }

        $variation = $this->upsertVariation($product, $dto, $source, $existing);

        return [
            'status' => $variation['created'] ? 'created' : 'updated',
            'price_changed' => $variation['price_changed'] && !$variation['created'],
        ];
    }

    /**
     * Mapped category: the row becomes a variation of the admin-made product the
     * category points at. Nothing about that product is written.
     *
     * Throws (counted as an error by sync(), nothing moved) when the target cannot
     * safely host the row — see the class docblock's MAPPED CATEGORIES section.
     *
     * @return array{status:string,price_changed:bool}
     */
    private function upsertMappedVariation(SupplierProduct $dto, SupplierCategory $supplierCategory, string $source, ?ProductsVariation $existing): array
    {
        $product = $supplierCategory->product;

        if (!$product) {
            throw new SupplierRowRefused(SupplierRowRefused::MAPPED_MISSING, sprintf(
                'Supplier category "%s" is mapped to product #%d, which no longer exists.',
                $supplierCategory->name,
                $supplierCategory->product_id
            ));
        }

        if (filled($product->external_source)) {
            // Its own supplier's sweeps (markWithdrawnProducts / grouped rollup)
            // would mark our rows withdrawn whenever that product goes.
            throw new SupplierRowRefused(SupplierRowRefused::MAPPED_FOREIGN, sprintf(
                'Supplier category "%s" is mapped to product #%d, which is imported from "%s"; map it to a product you created instead.',
                $supplierCategory->name,
                $product->id,
                $product->external_source
            ));
        }

        if (!self::productAcceptsRow((int) $product->product_type_id, (int) $dto->productTypeId)) {
            // The product type decides which recipient field the storefront asks
            // for; a mismatch would place supplier orders with no link / player id.
            throw new SupplierRowRefused(SupplierRowRefused::MAPPED_TYPE_MISMATCH, sprintf(
                'Supplier category "%s" is mapped to product #%d of type %d, but its rows need type %d.',
                $supplierCategory->name,
                $product->id,
                (int) $product->product_type_id,
                (int) $dto->productTypeId
            ));
        }

        $variation = $this->upsertVariation($product, $dto, $source, $existing);

        return [
            'status' => $variation['created'] ? 'created' : 'updated',
            'price_changed' => $variation['price_changed'] && !$variation['created'],
        ];
    }

    /**
     * A row an admin moved onto a product of their own (`manual_product`, set by
     * VariationPlacementObserver): every Swift "YouTube …" row as a plan of one
     * "YouTube" product. Cost, price and stock keep syncing where it is; its old
     * per-row product is no longer maintained, so staff may switch it off or
     * delete it, and unticking the lock rebuilds it on the next run.
     *
     * The same type check as a mapped category: staff can change the parent's
     * type after the move, and the type decides which recipient field the
     * storefront collects.
     *
     * @return array{status:string,price_changed:bool}
     */
    private function upsertLockedVariation(SupplierProduct $dto, ProductsVariation $variation, string $source): array
    {
        $product = Product::withoutGlobalScope('cms_draft_flag')->find($variation->product_id);

        if (!$product) {
            throw new SupplierRowRefused(SupplierRowRefused::LOCKED_MISSING, sprintf(
                'Variation #%d is kept in product #%d, which no longer exists.',
                $variation->id,
                $variation->product_id
            ));
        }

        if (!self::productAcceptsRow((int) $product->product_type_id, (int) $dto->productTypeId)) {
            throw new SupplierRowRefused(SupplierRowRefused::LOCKED_TYPE_MISMATCH, sprintf(
                'Variation #%d is kept in product #%d of type %d, but its supplier row needs type %d.',
                $variation->id,
                $product->id,
                (int) $product->product_type_id,
                (int) $dto->productTypeId
            ));
        }

        $result = $this->upsertVariation($product, $dto, $source, $variation);

        return ['status' => 'updated', 'price_changed' => $result['price_changed']];
    }

    /**
     * Resolve (creating on first sync) the single product a grouped category
     * imports into.
     *
     * `external_source` + `external_id` are load-bearing, not bookkeeping:
     * SupplierOrderFulfillment::fulfill() resolves the connector from
     * `$variation->product->external_source` and returns early when
     * `$variation->product->external_id` is null. A grouped product missing either
     * would let the CMS approve orders that are then never placed at the supplier —
     * silently, with no refund.
     *
     * Everything an admin can see is seeded ONCE and never re-written: name,
     * product type and image belong to whoever curates the storefront, exactly as
     * `$product->image` already does on the per-product path. Only `subcategory_id`
     * is re-asserted, so re-mapping the category in the CMS still moves the product
     * — unless an admin moved it by hand (`manual_subcategory`).
     */
    private function ensureGroupProduct(
        SupplierCategory $supplierCategory,
        SupplierProduct $dto,
        Subcategory $subcategory,
        string $source
    ): Product {
        if (isset($this->groupProducts[$supplierCategory->id])) {
            return $this->groupProducts[$supplierCategory->id];
        }

        $externalId = self::groupExternalId($supplierCategory);

        // Looked up per supplier: two accounts of one platform (usharez and Mobile Zone) use
        // the same category ids, and each owns its own grouped product. Orders resolve the
        // supplier from the variation, never from this id alone.
        $product = Product::withoutGlobalScope('cms_draft_flag')
            ->where('external_id', $externalId)
            ->where(fn ($q) => $q->where('external_source', $source)->orWhereNull('external_source'))
            ->first();

        if ($product && $product->external_source !== $source) {
            // Two suppliers claiming one synthetic id would make the fulfilment
            // lookup resolve the wrong connector. Refuse rather than hijack.
            throw new SupplierRowRefused(SupplierRowRefused::GROUP_FOREIGN, sprintf(
                'Grouped product %s already belongs to supplier "%s"; refusing to claim it for "%s".',
                $externalId,
                (string) $product->external_source,
                $source
            ));
        }

        if (!$product) {
            $name = trim((string) $supplierCategory->name) ?: 'Category';

            $product = new Product();
            $product->external_source = $source;
            $product->external_id = $externalId;
            // Suffixed with the supplier category id, not the synthetic product id —
            // same uniqueness, without "group" turning up in a customer-facing URL.
            $product->slug = $this->uniqueSlug($name, $supplierCategory->external_id, $source);
            // The supplier category's artwork is the only image a grouped product
            // can be seeded with — its rows are sizes of one thing, not distinct
            // products. An admin's CMS upload replaces it permanently.
            $product->image = $supplierCategory->image;
            // Seeded from the first row; every row in a grouped category collects
            // the same recipient, so they always agree.
            $product->product_type_id = $dto->productTypeId;
            $product->is_active = 1;
            $product->ht_pos = Product::nextHtPos();
            $this->setTranslations($product, ['name' => $name, 'description' => '']);
        }

        if (!$product->manual_subcategory) {
            $product->subcategory_id = $subcategory->id;
        }
        $product->cms_draft_flag = 0;
        Product::applyingSystemPlacement(fn () => $product->save());

        return $this->groupProducts[$supplierCategory->id] = $product;
    }

    /**
     * Upsert the variation carrying one supplier row's price and availability.
     *
     * The lookup is by (source, external_id) and NOT by parent product on purpose:
     * that is what lets a variation MOVE onto the grouped product when a category's
     * grouping is switched on — and back off again — instead of being duplicated.
     * It keeps its id, so every `orders.product_variation_id` already pointing at it
     * stays valid and order history survives the switch.
     *
     * @return array{created:bool,price_changed:bool}
     */
    private function upsertVariation(
        Product $product,
        SupplierProduct $dto,
        string $source,
        ?ProductsVariation $variation
    ): array {
        $externalId = $dto->externalId;
        $name = trim($dto->name) ?: 'Product'; // never the id: this becomes a public name and slug
        $cost = $dto->unitCost;

        $isNew = $variation === null;
        if ($isNew) {
            $variation = new ProductsVariation();
            $variation->external_id = $externalId;
            $variation->slug = $this->uniqueSlug($name, $externalId, $source);
            // Admin-owned from here on (see class docblock's ownership table):
            // is_active and the translated name/description are set once, at
            // creation, and never written again by this sync.
            $variation->is_active = 1;
            $this->setTranslations($variation, ['name' => $name, 'description' => '']);
            // A coin product is priced per coin by the supplier; `price` is decimal(12,2),
            // so it is stored per coinPricingUnit() coins (ProductsVariation::pricingUnit()).
            // Seeded once, like product_type_id — admin-owned afterwards.
            // Only for a row that really is per-coin: a fixed package grouped under a coin product is
            // sold as one unit, and a unit seeded on it would show "price per 10".
            if ((int) $product->product_type_id === Product::TYPE_COIN && (int) $dto->productTypeId === Product::TYPE_COIN && !$variation->unit_amount) {
                $variation->unit_amount = self::coinPricingUnit($cost);
            }
        }

        // A Social Media Service is priced per 1,000 (socialPricingUnit()), as the panel quotes it.
        // Unlike the coin seed above this also applies to an existing row (one that
        // just moved onto a grouped type-5 product): left at 1, a sub-cent per-unit
        // cost rounds `price` to $0.00 and the order is free.
        //
        // A row that already holds an owned price is not seeded: that figure was set per
        // unit, and reading it as the price of 1,000 would sell an $8 package for a cent.
        // It stays off sale until staff set the unit and the price together.
        $holdForRepricing = false;
        if ((int) $product->product_type_id === Product::TYPE_SOCIAL && !$variation->unit_amount) {
            if ($variation->exists && ($variation->manual_price
                || $variation->priceVariations()->whereNull('profit_percentage')->exists())) {
                Log::warning('Owned price needs re-pricing before this variation can sell per 1,000', ['variation_id' => $variation->id]);
                $holdForRepricing = true;
            } else {
                $variation->unit_amount = self::socialPricingUnit($cost);
            }
        }

        // A row an admin moved (manual_product) already sits under $product, which
        // upsertLockedVariation() passed in; this never moves it anywhere else.
        if (!$variation->manual_product) {
            $variation->product_id = $product->id;
        }
        // Who fulfils it travels with the variation, not the parent: a mapped
        // category's parent is an admin product with no external_source.
        $variation->external_source = $source;

        // ht_pos is admin-owned (the CMS drag-and-drop order): assigned once, at
        // the END of the table-wide order, and never rewritten — so an import only
        // appends and the admin's order survives every sync. The max is global,
        // not per-product, because the CMS order is global; a per-product max
        // collided with other products' positions and the ties shuffled. Applied
        // to re-parented rows still at NULL too, or a category grouped after its
        // first import would keep half its dropdown unordered.
        if ($variation->ht_pos === null) {
            $variation->ht_pos = ProductsVariation::nextHtPos();
        }

        $profit = $variation->effectiveProfitPercentage();
        // `price` is per pricingUnit() units (1,000 coins for a coin variation), so a
        // per-coin cost doesn't round to a free $0.00.
        $newPrice = ProductsVariation::computeSellingPrice($cost * $variation->pricingUnit(), $profit);
        // manual_price ("Price" locked, see ProductsVariationObserver): an admin
        // edited this variation's price directly, so cost keeps syncing but price
        // is theirs from now on.
        $priceChanged = (!$variation->manual_price && abs((float) $variation->price - $newPrice) > 0.0001)
            || abs((float) $variation->external_price - $cost) > 0.0001;

        $variation->cost_price = $cost;
        $variation->external_price = $cost;
        if (!$variation->manual_price) {
            $variation->price = $newPrice;
        }
        $variation->external_type = $dto->externalType;
        $variation->external_qty_values = $this->normalizeQtyValues($dto->qtyValues);
        // Sync-owned and rewritten every run; null means this run has none (the
        // page couldn't be read), so the last good copy is kept.
        if ($dto->details !== null) {
            $variation->external_details = $dto->details;
        }
        // What checkout asks for. Same rule: null = the connector declares nothing, so the
        // product type decides and a stored list is left alone. A malformed declaration
        // refuses this row (counted and explained), it never reaches an order.
        if ($dto->inputs !== null) {
            try {
                $variation->input_fields = \App\Services\Orders\InputSpec::normaliseList($dto->inputs);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException('Invalid checkout inputs from the supplier: ' . $e->getMessage(), 0, $e);
            }
        }
        // Same rule, staff-only (hidden from the public payload: it carries cost).
        if ($dto->supplierOffer !== null) {
            $variation->supplier_offer = $dto->supplierOffer;
        }
        // A zero price is not for sale, whatever the feed says: suppliers do list rows at 0,
        // and a sub-cent cost rounds down to $0.00. A later sync with a real price, or a
        // manual price, puts it back on sale with no admin action.
        $variation->supplier_status = $dto->available && !$holdForRepricing && (float) $variation->price > 0
            ? Product::SUPPLIER_AVAILABLE
            : Product::SUPPLIER_OUT_OF_STOCK;
        $variation->cms_draft_flag = 0;
        Product::applyingSystemPlacement(
            fn () => ProductsVariation::applyingSystemPricing(fn () => $variation->save())
        );

        return ['created' => $isNew, 'price_changed' => $priceChanged];
    }

    /**
     * The (source, external_id) lookup used to decide whether a supplier row is
     * new, plus the orphan-reclaim fallback.
     */
    private function findVariation(string $externalId, string $source): ?ProductsVariation
    {
        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('external_id', $externalId)
            ->where(fn ($q) => $q->where('external_source', $source)
                // Rows written before the column existed and missed by the backfill.
                ->orWhere(fn ($q) => $q->whereNull('external_source')
                    ->whereHas('product', fn ($q) => $q->withoutGlobalScope('cms_draft_flag')
                        ->where('external_source', $source))))
            ->first();

        return $variation ?: $this->reclaimOrphanVariation($externalId, $source);
    }

    /**
     * Take back a supplier variation that was moved onto a product no supplier owns.
     *
     * Admins did this by hand to fake a variation dropdown before grouping existed
     * (moving "16.5 GB" onto "Alfa Direct Recharge" in the CMS). The move is worse
     * than cosmetic: SupplierOrderFulfillment::fulfill() bails when the parent
     * product has no `external_id`, so an order for that variation is charged to
     * the customer and then never placed at the supplier — silently, with no refund.
     * And leaving it there would make the next sync create a second copy under the
     * supplier's own product, so the storefront would sell the same bundle twice
     * with only one of them working.
     *
     * Scoped to parents with a NULL `external_source`: a product belonging to
     * ANOTHER supplier is that supplier's business, never ours to take. And to
     * variations with no `external_source` of their own: one that has it is either
     * ours (found by findVariation()) or another supplier's sitting under a mapped
     * admin product — Perfect Panel service ids are plain numbers and collide.
     */
    private function reclaimOrphanVariation(string $externalId, string $source): ?ProductsVariation
    {
        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('external_id', $externalId)
            ->whereNull('external_source')
            ->whereHas('product', fn ($q) => $q->withoutGlobalScope('cms_draft_flag')
                ->whereNull('external_source'))
            ->first();

        if ($variation) {
            Log::warning('Reclaimed a supplier variation from a non-supplier product', [
                'source' => $source,
                'external_id' => $externalId,
                'variation_id' => $variation->id,
                'from_product_id' => $variation->product_id,
            ]);
        }

        return $variation;
    }

    /**
     * Ensure a local Category + Subcategory exist for the supplier category and
     * cache their ids back onto the supplier_categories row.
     *
     * A subcategory created here for a NON-grouped category is flagged
     * `show_products_in_category`, so the storefront lists its products directly
     * on the category page. Caching its id back keeps later syncs on the same row.
     *
     * @return array{0:Category,1:Subcategory}
     */
    private function ensureLocalTree(SupplierCategory $supplierCategory, string $source): array
    {
        $name = $supplierCategory->name ?: 'Category';

        $category = $supplierCategory->category_id
            ? Category::withoutGlobalScope('cms_draft_flag')->find($supplierCategory->category_id)
            : null;

        if (!$category) {
            $category = new Category();
            $category->slug = $this->uniqueSlug($name, 'cat-' . $supplierCategory->external_id, $source);
            $category->image = $supplierCategory->image;
            $category->is_active = 1;
            $category->cms_draft_flag = 0;
            $this->setTranslations($category, ['title' => $name, 'description' => '']);
            $category->save();
        } elseif ($this->shouldRefreshImage($category->image)) {
            $category->image = $supplierCategory->image;
            $category->save();
        }

        $subcategory = $supplierCategory->subcategory_id
            ? Subcategory::withoutGlobalScope('cms_draft_flag')->find($supplierCategory->subcategory_id)
            : null;

        if (!$subcategory) {
            $subcategory = new Subcategory();
            $subcategory->category_id = $category->id;
            $subcategory->slug = $this->uniqueSlug($name, 'sub-' . $supplierCategory->external_id, $source);
            $subcategory->image = $supplierCategory->image;
            $subcategory->is_active = 1;
            // The admin mapped this supplier category to a Category only. The FK
            // still needs a subcategory to hold the products, but a non-grouped
            // import should list them directly on the category page, so this one
            // is hidden as a storefront level. A grouped category keeps a visible
            // subcategory, and an admin-picked one is never reached here.
            $subcategory->show_products_in_category = !$supplierCategory->group_as_single_product;
            $subcategory->cms_draft_flag = 0;
            $this->setTranslations($subcategory, ['title' => $name, 'description' => '']);
            $subcategory->save();
        } elseif ($this->shouldRefreshImage($subcategory->image)) {
            $subcategory->image = $supplierCategory->image;
            $subcategory->save();
        }

        if ($supplierCategory->category_id !== $category->id || $supplierCategory->subcategory_id !== $subcategory->id) {
            $supplierCategory->category_id = $category->id;
            $supplierCategory->subcategory_id = $subcategory->id;
            $supplierCategory->save();
        }

        return [$category, $subcategory];
    }

    /**
     * Mark products (and their variations) `supplier_status = WITHDRAWN` when
     * they are no longer in the feed at all, or belong to a category whose
     * import was disabled. This is the ONLY thing that overrides an admin's
     * `is_active` choice — everything else (plain out-of-stock, an admin
     * turning a row off) is handled without touching it at all (see the class
     * docblock's ownership table). `is_active` itself is never read or
     * written here.
     *
     * @param SupplierProduct[] $products
     * @param string[]|null $scopes external_id prefixes the connector vouched for
     *                              (see PartialCatalogAware); null = whole catalog
     */
    private function markWithdrawnProducts(array $products, $enabled, string $source, ?array $scopes = null): int
    {
        $keepExternalIds = [];
        foreach ($products as $dto) {
            $supplierCategory = $enabled->get($dto->categoryExternalId);
            // A grouped category's rows live as variations, so their ids no longer
            // name a product. Leaving them in the keep-set is what would strand the
            // per-row product shells from before grouping was turned on, alive but
            // childless — this is what retires them on the first grouped sync.
            // Same for a mapped category, whose rows live under an admin product.
            if ($supplierCategory && !$supplierCategory->group_as_single_product && !$supplierCategory->product_id) {
                $keepExternalIds[] = $dto->externalId;
            }
        }

        // Grouped products are keyed by a synthetic id that never appears in a feed,
        // so nothing else can keep them alive here. Their status follows their
        // variations instead — see reconcileGroupedCategories().
        // A mapped category no longer feeds its grouped product, so it retires.
        foreach ($enabled as $supplierCategory) {
            if ($supplierCategory->group_as_single_product && !$supplierCategory->product_id) {
                $keepExternalIds[] = self::groupExternalId($supplierCategory);
            }
        }

        // Products whose rows a mapping refused: nothing was moved, so nothing retires.
        $keepExternalIds = array_values(array_unique([...$keepExternalIds, ...$this->keptParents]));

        // The connector assembles its catalog from several endpoints and reached
        // none of them this run — it can't vouch for anything, so touch nothing.
        if ($scopes === []) {
            return 0;
        }

        $query = Product::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', $source)
            ->where(function ($q) {
                $q->whereNull('supplier_status')
                    ->orWhere('supplier_status', '!=', Product::SUPPLIER_WITHDRAWN);
            });

        // Limit to the families actually fetched; products outside them were
        // simply not observed this run, not withdrawn.
        if (!empty($scopes)) {
            $query->where(function ($q) use ($scopes) {
                foreach ($scopes as $prefix) {
                    $q->orWhere('external_id', 'like', $prefix . '%');
                }
            });
        }

        if (!empty($keepExternalIds)) {
            $query->whereNotIn('external_id', $keepExternalIds);
        }

        $count = 0;
        foreach ($query->get() as $product) {
            $product->supplier_status = Product::SUPPLIER_WITHDRAWN;
            $product->save();
            ProductsVariation::withoutGlobalScope('cms_draft_flag')
                ->where('product_id', $product->id)
                ->update(['supplier_status' => Product::SUPPLIER_WITHDRAWN]);
            $count++;
        }

        return $count;
    }

    /**
     * The grouped equivalent of markWithdrawnProducts(): in a grouped category a
     * withdrawn supplier row is a dead VARIATION of a still-live product, not a
     * dead product, so it needs its own sweep. Only `supplier_status` is ever
     * written here — never `is_active` (admin-owned; see the class docblock).
     *
     * The grouped product's own `supplier_status` rolls up from its variations —
     * available while any size is, out_of_stock while any size is (but none
     * available), withdrawn once every size is — which also means it comes back
     * on its own the moment the supplier restocks a single size, with no admin
     * action either way.
     *
     * @param SupplierProduct[] $products
     * @param string[]|null $scopes external_id prefixes the connector vouched for
     */
    private function reconcileGroupedCategories(array $products, $enabled, string $source, ?array $scopes = null): int
    {
        // Nothing reachable this run — see markWithdrawnProducts().
        if ($scopes === []) {
            return 0;
        }

        $count = 0;

        foreach ($enabled as $supplierCategory) {
            // Mapping wins over grouping (see upsertProduct()), unless it refused rows that
            // are therefore still in the grouped product.
            $holdsRefusedRows = in_array(self::groupExternalId($supplierCategory), $this->keptParents, true);
            if (!$holdsRefusedRows && (!$supplierCategory->group_as_single_product || $supplierCategory->product_id)) {
                continue;
            }

            $product = Product::withoutGlobalScope('cms_draft_flag')
                ->where('external_source', $source)
                ->where('external_id', self::groupExternalId($supplierCategory))
                ->first();

            if (!$product) {
                continue; // never synced (category enabled after the last run)
            }

            // Rows the feed still lists this run, regardless of available/
            // out_of_stock — upsertGroupedVariation() already set each row's own
            // supplier_status. This keep-set exists only to find rows the feed
            // dropped entirely.
            $keepExternalIds = [];
            foreach ($products as $dto) {
                if ($dto->categoryExternalId === $supplierCategory->external_id) {
                    $keepExternalIds[] = $dto->externalId;
                }
            }

            $query = ProductsVariation::withoutGlobalScope('cms_draft_flag')
                ->where('product_id', $product->id)
                ->where(function ($q) {
                    $q->whereNull('supplier_status')
                        ->orWhere('supplier_status', '!=', Product::SUPPLIER_WITHDRAWN);
                })
                // A hand-added variation on a grouped product is the admin's, not
                // the sync's, and is never marked withdrawn by a supplier's silence.
                ->whereNotNull('external_id');

            // Same rule as the product sweep: only families the connector actually
            // reached may be treated as withdrawn.
            if (!empty($scopes)) {
                $query->where(function ($q) use ($scopes) {
                    foreach ($scopes as $prefix) {
                        $q->orWhere('external_id', 'like', $prefix . '%');
                    }
                });
            }

            if (!empty($keepExternalIds)) {
                $query->whereNotIn('external_id', $keepExternalIds);
            }

            foreach ($query->get() as $variation) {
                $variation->supplier_status = Product::SUPPLIER_WITHDRAWN;
                $variation->save();
                $count++;
            }

            $variationStatuses = ProductsVariation::withoutGlobalScope('cms_draft_flag')
                ->where('product_id', $product->id)
                ->whereNotNull('external_id')
                ->pluck('supplier_status');

            $rollup = match (true) {
                $variationStatuses->contains(Product::SUPPLIER_AVAILABLE) => Product::SUPPLIER_AVAILABLE,
                $variationStatuses->contains(Product::SUPPLIER_OUT_OF_STOCK) => Product::SUPPLIER_OUT_OF_STOCK,
                default => Product::SUPPLIER_WITHDRAWN,
            };

            if ($product->supplier_status !== $rollup) {
                $product->supplier_status = $rollup;
                $product->save();
            }
        }

        return $count;
    }

    /**
     * The mapped-category equivalent of reconcileGroupedCategories(): this
     * supplier's variations sitting under admin-made products (parent
     * `external_source` NULL) — mapped there by a category, or moved there by an
     * admin (`manual_product`) — that no enabled category listed this run become
     * WITHDRAWN. One query covers a row dropped from the feed, a category whose
     * import was disabled, and a mapping cleared while import was off.
     * A row whose mapping was cleared while still enabled was already moved back
     * to its own product by upsertVariation() and is no longer under such a parent.
     *
     * Only the variation's `supplier_status` is written — never the admin's
     * product, which listable() hides by itself once nothing in it is for sale.
     *
     * @param SupplierProduct[] $products
     * @param string[]|null $scopes external_id prefixes the connector vouched for
     */
    private function reconcileMappedVariations(array $products, $enabled, string $source, ?array $scopes = null): int
    {
        // Nothing reachable this run — see markWithdrawnProducts().
        if ($scopes === []) {
            return 0;
        }

        // Every row of an enabled category, whatever its mode. By now this run has
        // already moved each unlocked row back under its own product, so a row still
        // under an admin product is either mapped or locked there by an admin
        // (manual_product) — and both stay alive while the feed lists them.
        $keepExternalIds = [];
        foreach ($products as $dto) {
            if ($enabled->get($dto->categoryExternalId)) {
                $keepExternalIds[] = $dto->externalId;
            }
        }

        $query = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', $source)
            ->whereNotNull('external_id')
            ->whereHas('product', fn ($q) => $q->withoutGlobalScope('cms_draft_flag')
                ->whereNull('external_source'))
            ->where(function ($q) {
                $q->whereNull('supplier_status')
                    ->orWhere('supplier_status', '!=', Product::SUPPLIER_WITHDRAWN);
            });

        if (!empty($scopes)) {
            $query->where(function ($q) use ($scopes) {
                foreach ($scopes as $prefix) {
                    $q->orWhere('external_id', 'like', $prefix . '%');
                }
            });
        }

        if (!empty($keepExternalIds)) {
            $query->whereNotIn('external_id', $keepExternalIds);
        }

        $count = 0;
        foreach ($query->get() as $variation) {
            $variation->supplier_status = Product::SUPPLIER_WITHDRAWN;
            $variation->save();
            $count++;
        }

        return $count;
    }

    /**
     * May the sync overwrite this image with the supplier's current one?
     *
     * Only when it is empty or is itself a supplier URL. A local disk path means an
     * admin uploaded the image on the CMS page, and that choice is permanent — it is
     * the whole point of the CMS image field on imported rows.
     */
    private function shouldRefreshImage(?string $current): bool
    {
        $current = trim((string) $current);

        return $current === '' || Str::startsWith($current, ['http://', 'https://', '//']);
    }

    /** Normalise qty_values (null | list of amounts | {min,max}) for storage. */
    private function normalizeQtyValues($qtyValues): ?array
    {
        if ($qtyValues === null || $qtyValues === '') {
            return null;
        }
        if (is_array($qtyValues)) {
            return $qtyValues;
        }
        return ['value' => $qtyValues];
    }

    /** The name/title/slug columns are varchar(191); strict mode refuses a longer value. */
    private function clampColumn(string $value, int $max = 191): string
    {
        return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max)) : $value;
    }

    private function setTranslations($model, array $values): void
    {
        foreach ($values as $attr => $value) {
            if (in_array($attr, ['name', 'title'], true) && is_string($value)) {
                $values[$attr] = $this->clampColumn($value);
            }
        }

        foreach ($this->locales() as $locale) {
            foreach ($values as $attr => $value) {
                $model->translateOrNew($locale)->{$attr} = $value;
            }
        }
    }

    private function locales(): array
    {
        try {
            $locales = \Hellotreedigital\Cms\Models\Language::pluck('slug')->filter()->all();
        } catch (\Throwable $e) {
            $locales = [];
        }
        return $locales ?: ['en', 'ar'];
    }

    private function uniqueSlug(string $name, string $suffix, string $source): string
    {
        // The slug column is varchar(191) and the keyed suffix below adds 13 characters.
        $base = rtrim(mb_substr(Str::slug($name), 0, 178), '-');
        if ($base === '') {
            $base = $source;
        }
        // A keyed hash, not the id: the supplier's id is hidden from the API, and a public
        // slug must not carry it. Stable per row, so a rerun gives the same value.
        return $base . '-' . substr(hash_hmac('sha256', $source . '|' . $suffix, (string) config('app.key')), 0, 12);
    }
}
