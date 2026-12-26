<?php

namespace App\Services\Cms;

use App\Category;
use App\Product;
use App\ProductsVariation;
use App\Subcategory;
use Illuminate\Support\Facades\DB;

/**
 * Turns catalog CSV rows into a reviewed set of writes.
 *
 * Two phases on purpose. plan() reads and decides but writes nothing, so an admin sees
 * exactly what a file will do — including which rows it refuses — before anything
 * happens. apply() then performs only what was planned. A bulk catalog edit that cannot
 * be previewed is a bulk catalog accident.
 *
 * THE RULE THAT MATTERS: a product with an `external_source` is owned by its supplier
 * connector. Its name, price and availability are re-derived on every `{supplier}:sync`
 * from the supplier's own feed, and its selling price is recomputed from cost ×
 * profit% by the sync (ProductsVariation::effectiveProfitPercentage()). Editing one here would be silently
 * reverted at the next sync, or would fight the markup engine until it was. Those rows
 * are reported as skipped, never written, and never created.
 */
class CatalogImporter
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    public const ERROR = 'error';

    /** Columns an admin may set through the CSV, with their cast. */
    private const PRODUCT_COLUMNS = [
        'product_type_id' => 'int',
        'product_is_active' => 'bool',
    ];

    private const VARIATION_COLUMNS = [
        'cost_price' => 'float',
        'price' => 'decimal',
        'profit_percentage' => 'decimal',
        'unit_amount' => 'int',
        'variation_is_active' => 'bool',
    ];

    /** Columns stored in a varchar(191), one per language. */
    private const SHORT_TEXTS = ['product_name', 'variation_name', 'variation_unit_label'];

    private const MAX_TEXT = 191;

    /** Well inside the whole-number columns (`unit_amount` is an unsigned int). */
    private const MAX_NUMBER = 999999999;

    /** "1"/"0", and the words a spreadsheet may write for them. */
    private const YES = ['1', 'true', 'yes', 'y'];
    private const NO = ['0', 'false', 'no', 'n'];

    /** @var int[]|null */
    private ?array $productTypeIds = null;

    /** product_ column => model attribute. */
    private const PRODUCT_ATTRIBUTE = [
        'product_type_id' => 'product_type_id',
        'product_is_active' => 'is_active',
    ];

    private const VARIATION_ATTRIBUTE = [
        'cost_price' => 'cost_price',
        'price' => 'price',
        'profit_percentage' => 'profit_percentage',
        'unit_amount' => 'unit_amount',
        'variation_is_active' => 'is_active',
    ];

    /**
     * Decide what each row would do. Writes nothing.
     *
     * @return array<int, array> one entry per input row
     */
    public function plan(array $rows): array
    {
        $locales = CatalogCsv::locales();
        $plan = [];

        // Slugs the file itself is about to create, so a second row naming the same new
        // product reads as "update the one being created", not "create it twice".
        $pendingProducts = [];
        $pendingVariations = [];

        foreach ($rows as $row) {
            $plan[] = $this->planRow($row, $locales, $pendingProducts, $pendingVariations);
        }

        return $plan;
    }

    private function planRow(array $row, array $locales, array &$pendingProducts, array &$pendingVariations): array
    {
        $line = $row['__line'] ?? null;
        $productSlug = (string) ($row['product_slug'] ?? '');
        $variationSlug = (string) ($row['variation_slug'] ?? '');

        $entry = [
            'line' => $line,
            'product_slug' => $productSlug,
            'variation_slug' => $variationSlug,
            'action' => self::ERROR,
            'reason' => null,
            'changes' => [],
        ];

        if ($productSlug === '') {
            $entry['reason'] = 'product_slug is empty.';

            return $entry;
        }

        $product = Product::withoutGlobalScope('cms_draft_flag')
            ->where('slug', $productSlug)
            ->first();

        if ($product && filled($product->external_source)) {
            $entry['action'] = self::SKIPPED;
            $entry['reason'] = "Owned by the '{$product->external_source}' supplier sync — edit its profit % on the product page instead.";

            return $entry;
        }

        $creatingProduct = !$product && !isset($pendingProducts[$productSlug]);

        // The sync and the editor only produce URL-safe slugs. Anything else from a file ends
        // up in a public URL and, starting with = or +, as a formula in the next export.
        foreach (['product_slug' => $productSlug, 'variation_slug' => $variationSlug] as $column => $slug) {
            if ($slug !== '' && !preg_match('/^[\pL\pN][\pL\pN_-]*$/u', $slug)) {
                $entry['reason'] = "{$column} may only contain letters, numbers, hyphens and underscores.";

                return $entry;
            }

            if (mb_strlen($slug) > self::MAX_TEXT) {
                $entry['reason'] = "{$column} is longer than " . self::MAX_TEXT . ' characters.';

                return $entry;
            }
        }

        // Resolve the placement before deciding anything, so a bad slug is an error on
        // this row rather than a half-applied product later.
        $subcategoryId = null;

        if (filled($row['subcategory_slug'] ?? null)) {
            $subcategory = $this->resolveSubcategory($row);

            if (!$subcategory) {
                $entry['reason'] = 'No subcategory "' . $row['subcategory_slug'] . '"'
                    . (filled($row['category_slug'] ?? null) ? ' under category "' . $row['category_slug'] . '"' : '')
                    . '.';

                return $entry;
            }

            $subcategoryId = $subcategory->id;
        }

        if ($creatingProduct && !$subcategoryId) {
            $entry['reason'] = 'A new product needs a subcategory_slug.';

            return $entry;
        }

        // Resolved whether or not the product exists yet. It used to be looked up only for
        // an existing product, so naming a new slug skipped both checks below, and apply
        // then found the row by slug, moved it to the new product and overwrote its price.
        $variation = $variationSlug !== ''
            ? ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('slug', $variationSlug)->first()
            : null;

        if ($variation && (filled($variation->external_id) || filled($variation->supplierSource()))) {
            $entry['action'] = self::SKIPPED;
            $entry['reason'] = 'Variation is supplier-imported — its price is derived from cost × profit %.';

            return $entry;
        }

        if ($variation && (!$product || (int) $variation->product_id !== (int) $product->id)) {
            $entry['action'] = self::SKIPPED;
            $entry['reason'] = 'Variation "' . $variationSlug . '" belongs to another product.';

            return $entry;
        }

        // A number cell is cast with (float), which reads "1,250.00" as 1 and "$1250" or
        // "abc" as 0: a formatted spreadsheet cell became a $1 price that a customer bought.
        if ($problem = $this->badNumber($row) ?? $this->badWord($row) ?? $this->tooLong($row, $locales)) {
            $entry['reason'] = $problem;

            return $entry;
        }

        // A new variation is on sale at whatever price it is created with, so the file has to
        // give it one. A later line for the same slug only updates it.
        $creatingVariation = $variationSlug !== '' && !$variation && !isset($pendingVariations[$variationSlug]);
        $newPrice = $creatingVariation ? $this->newVariationPrice($row) : null;

        if ($creatingVariation && ($newPrice === null || $newPrice <= 0 || $newPrice > VariationPricing::MAX_PRICE)) {
            $entry['reason'] = $newPrice === null
                ? 'A new variation needs a price, or a cost_price and a profit_percentage.'
                : 'This would give the new variation a price of ' . $newPrice . '. It must be above 0 and at most ' . number_format(VariationPricing::MAX_PRICE) . '.';

            return $entry;
        }

        if ($variation && ($problem = $this->pricedTooHigh($variation, $row))) {
            $entry['reason'] = $problem;

            return $entry;
        }

        $changes = [];

        if ($creatingProduct) {
            $entry['action'] = self::CREATE;
            $changes['product'] = ['(new product)' => [null, $productSlug]];
            $pendingProducts[$productSlug] = true;
        } elseif ($product) {
            $productChanges = $this->diffProduct($product, $row, $subcategoryId, $locales);

            if ($productChanges) {
                $changes['product'] = $productChanges;
            }
        }

        if ($variationSlug !== '') {
            if (!$variation) {
                $changes['variation'] = ['(new variation)' => [null, $variationSlug]]
                    + ($newPrice !== null ? ['price' => [null, $newPrice]] : []);
                $pendingVariations[$variationSlug] = true;
            } else {
                $variationChanges = $this->diffVariation($variation, $row, $locales);

                if ($variationChanges) {
                    $changes['variation'] = $variationChanges;
                }
            }
        }

        $entry['changes'] = $changes;

        if ($entry['action'] !== self::CREATE) {
            $entry['action'] = $changes ? self::UPDATE : self::UNCHANGED;
        }

        return $entry;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> attribute => [from, to] */
    private function diffProduct(Product $product, array $row, ?int $subcategoryId, array $locales): array
    {
        $changes = [];

        if ($subcategoryId && (int) $product->subcategory_id !== $subcategoryId) {
            $changes['subcategory_id'] = [$product->subcategory_id, $subcategoryId];
        }

        foreach (self::PRODUCT_COLUMNS as $column => $cast) {
            if ($this->absent($row, $column)) {
                continue;
            }

            $attribute = self::PRODUCT_ATTRIBUTE[$column];
            $new = $this->cast($row[$column], $cast);
            $old = $product->{$attribute};

            if (!$this->same($old, $new, $cast)) {
                $changes[$attribute] = [$old, $new];
            }
        }

        foreach (['product_name' => 'name', 'product_description' => 'description'] as $column => $attribute) {
            foreach ($locales as $locale) {
                $key = $column . '_' . $locale;

                if ($this->absent($row, $key)) {
                    continue;
                }

                $old = (string) optional($product->translate($locale))->{$attribute};

                if ($old !== (string) $row[$key]) {
                    $changes[$attribute . ' (' . $locale . ')'] = [$old, $row[$key]];
                }
            }
        }

        return $changes;
    }

    private function diffVariation(ProductsVariation $variation, array $row, array $locales): array
    {
        $changes = [];

        foreach (self::VARIATION_COLUMNS as $column => $cast) {
            if ($this->absent($row, $column)) {
                continue;
            }

            $attribute = self::VARIATION_ATTRIBUTE[$column];
            $new = $this->cast($row[$column], $cast);
            $old = $variation->{$attribute};

            if (!$this->same($old, $new, $cast)) {
                $changes[$attribute] = [$old, $new];
            }
        }

        $translated = [
            'variation_name' => 'name',
            'variation_description' => 'description',
            'variation_unit_label' => 'unit_label',
        ];

        foreach ($translated as $column => $attribute) {
            foreach ($locales as $locale) {
                $key = $column . '_' . $locale;

                if ($this->absent($row, $key)) {
                    continue;
                }

                $old = (string) optional($variation->translate($locale))->{$attribute};

                if ($old !== (string) $row[$key]) {
                    $changes[$attribute . ' (' . $locale . ')'] = [$old, $row[$key]];
                }
            }
        }

        return $changes;
    }

    /**
     * Perform the writes the plan describes.
     *
     * One transaction for the whole file: a catalog half-updated because row 400 was
     * malformed is worse than one not updated at all, and the admin has already seen
     * the errors in the preview.
     *
     * @return array{created: int, updated: int, skipped: int, unchanged: int}
     */
    public function apply(array $rows): array
    {
        $locales = CatalogCsv::locales();
        $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'unchanged' => 0];

        DB::transaction(function () use ($rows, $locales, &$summary) {
            $pendingProducts = [];
            $pendingVariations = [];

            foreach ($rows as $row) {
                $entry = $this->planRow($row, $locales, $pendingProducts, $pendingVariations);

                if (in_array($entry['action'], [self::SKIPPED, self::ERROR], true)) {
                    $summary['skipped']++;
                    continue;
                }

                if ($entry['action'] === self::UNCHANGED) {
                    $summary['unchanged']++;
                    continue;
                }

                $created = $this->write($row, $locales);
                $summary[$created ? 'created' : 'updated']++;
            }
        });

        return $summary;
    }

    /** @return bool whether a product was created */
    private function write(array $row, array $locales): bool
    {
        $productSlug = (string) $row['product_slug'];

        $product = Product::withoutGlobalScope('cms_draft_flag')->where('slug', $productSlug)->first();
        $created = false;

        if (!$product) {
            $subcategory = $this->resolveSubcategory($row);

            $product = new Product();
            $product->slug = $productSlug;
            $product->subcategory_id = $subcategory->id;
            $product->product_type_id = $this->cast($row['product_type_id'] ?? null, 'int') ?? 1;
            $product->is_active = $this->cast($row['product_is_active'] ?? null, 'bool') ?? 0;
            // Appended to the admin's CMS order; an existing position is never rewritten.
            $product->ht_pos = Product::nextHtPos();
            $created = true;
        } elseif (filled($row['subcategory_slug'] ?? null)) {
            $subcategory = $this->resolveSubcategory($row);

            if ($subcategory) {
                $product->subcategory_id = $subcategory->id;
            }
        }

        foreach (self::PRODUCT_COLUMNS as $column => $cast) {
            if ($this->absent($row, $column)) {
                continue;
            }

            $product->{self::PRODUCT_ATTRIBUTE[$column]} = $this->cast($row[$column], $cast);
        }

        $this->setTranslations($product, $row, $locales, [
            'product_name' => 'name',
            'product_description' => 'description',
        ]);

        $product->save();

        $variationSlug = (string) ($row['variation_slug'] ?? '');

        if ($variationSlug === '') {
            return $created;
        }

        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('slug', $variationSlug)
            ->first();

        if (!$variation) {
            $variation = new ProductsVariation();
            $variation->slug = $variationSlug;
            $variation->is_active = $this->cast($row['variation_is_active'] ?? null, 'bool') ?? 0;
            // No price here: without one in the file, ProductsVariationObserver::creating()
            // derives it from cost and profit %, as planRow() has checked and shown.
            $variation->ht_pos = ProductsVariation::nextHtPos();
        }

        $variation->product_id = $product->id;

        foreach (self::VARIATION_COLUMNS as $column => $cast) {
            if ($this->absent($row, $column)) {
                continue;
            }

            $variation->{self::VARIATION_ATTRIBUTE[$column]} = $this->cast($row[$column], $cast);
        }

        $this->setTranslations($variation, $row, $locales, [
            'variation_name' => 'name',
            'variation_description' => 'description',
            'variation_unit_label' => 'unit_label',
        ]);

        $variation->save();

        return $created;
    }

    private function setTranslations($model, array $row, array $locales, array $map): void
    {
        foreach ($map as $column => $attribute) {
            foreach ($locales as $locale) {
                $key = $column . '_' . $locale;

                if ($this->absent($row, $key)) {
                    continue;
                }

                $model->translateOrNew($locale)->{$attribute} = $row[$key];
            }
        }
    }

    private function resolveSubcategory(array $row): ?Subcategory
    {
        $query = Subcategory::withoutGlobalScope('cms_draft_flag')
            ->where('slug', $row['subcategory_slug']);

        // Subcategory slugs are only unique within a category, so when the file names
        // one, use it to disambiguate rather than taking whichever row comes first.
        if (filled($row['category_slug'] ?? null)) {
            $category = Category::withoutGlobalScope('cms_draft_flag')
                ->where('slug', $row['category_slug'])
                ->first();

            if (!$category) {
                return null;
            }

            $query->where('category_id', $category->id);
        }

        return $query->first();
    }

    /**
     * Is this cell asking to be left alone?
     *
     * A blank cell means "keep the current value", never "clear it" — the whole file is
     * a spreadsheet an admin may have only partly filled in, and an export/re-import
     * round trip has to be a no-op. Note fgetcsv returns '' for an empty field and never
     * null, so a null-only check would never fire on a real upload.
     */
    private function absent(array $row, string $key): bool
    {
        return !array_key_exists($key, $row) || $row[$key] === null || trim((string) $row[$key]) === '';
    }

    /** The first number cell that is not a plain, non-negative number, as a sentence. */
    private function badNumber(array $row): ?string
    {
        foreach (self::PRODUCT_COLUMNS + self::VARIATION_COLUMNS as $column => $cast) {
            if (!in_array($cast, ['int', 'float', 'decimal'], true) || $this->absent($row, $column)) {
                continue;
            }

            $value = trim((string) $row[$column]);

            // The one number that may be negative: the forms allow a profit of -100 to 10000,
            // and the export writes what they stored.
            if ($column === 'profit_percentage') {
                if (!preg_match('/^-?\d+(\.\d+)?$/', $value) || (float) $value < -100 || (float) $value > 10000) {
                    return "profit_percentage must be a plain number from -100 to 10000, with no percent sign; found \"{$value}\".";
                }

                continue;
            }

            $plain = $cast === 'int' ? ctype_digit($value) : is_numeric($value) && (float) $value >= 0;

            if (!$plain) {
                return $cast === 'int'
                    ? "{$column} must be a whole number, found \"{$value}\"."
                    : "{$column} must be a plain number such as 1250.50, with no thousands separator, currency sign or minus; found \"{$value}\".";
            }

            $most = $cast === 'int' ? self::MAX_NUMBER : VariationPricing::MAX_PRICE;

            if ((float) $value > $most) {
                return "{$column} can be at most " . number_format($most) . "; found \"{$value}\".";
            }

            if ($column === 'product_type_id' && !in_array((int) $value, $this->productTypeIds(), true)) {
                return "product_type_id {$value} does not exist; use one of " . implode(', ', $this->productTypeIds()) . '.';
            }
        }

        return null;
    }

    /** The first yes/no cell holding any other word, as a sentence. It used to be read as "no". */
    private function badWord(array $row): ?string
    {
        foreach (self::PRODUCT_COLUMNS + self::VARIATION_COLUMNS as $column => $cast) {
            if ($cast !== 'bool' || $this->absent($row, $column)) {
                continue;
            }

            $value = trim((string) $row[$column]);

            if (!in_array(strtolower($value), [...self::YES, ...self::NO], true)) {
                return "{$column} must be 1 or 0 (or yes/no, true/false); found \"{$value}\".";
            }
        }

        return null;
    }

    private function tooLong(array $row, array $locales): ?string
    {
        foreach (self::SHORT_TEXTS as $column) {
            foreach ($locales as $locale) {
                if (mb_strlen((string) ($row["{$column}_{$locale}"] ?? '')) > self::MAX_TEXT) {
                    return "{$column}_{$locale} is longer than " . self::MAX_TEXT . ' characters.';
                }
            }
        }

        return null;
    }

    /** @return int[] */
    private function productTypeIds(): array
    {
        return $this->productTypeIds ??= DB::table('product_type')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Whether the row's cost, profit % or unit would re-price an existing variation, publicly or
     * for a user type on a %, above what the price screens accept.
     */
    private function pricedTooHigh(ProductsVariation $variation, array $row): ?string
    {
        $after = new ProductsVariation();
        $given = false;

        foreach (['cost_price', 'profit_percentage', 'unit_amount'] as $column) {
            $inRow = !$this->absent($row, $column);
            $given = $given || $inRow;
            $after->{$column} = $inRow ? $this->cast($row[$column], self::VARIATION_COLUMNS[$column]) : $variation->{$column};
        }

        if (!$given || $after->cost_price === null) {
            return null;
        }

        $highest = max([
            $after->effectiveProfitPercentage(),
            ...$variation->priceVariations->pluck('profit_percentage')->filter(fn ($value) => $value !== null)->map(fn ($value) => (float) $value),
        ]);
        $price = ProductsVariation::computeSellingPrice((float) $after->cost_price * $after->pricingUnit(), $highest);

        return $price > VariationPricing::MAX_PRICE
            ? "This cost_price would give a price of {$price}, above the limit of " . number_format(VariationPricing::MAX_PRICE) . '.'
            : null;
    }

    /** What a new variation would be sold at, or null when the row does not say. */
    private function newVariationPrice(array $row): ?float
    {
        if (!$this->absent($row, 'price')) {
            return $this->cast($row['price'], 'decimal');
        }

        if ($this->absent($row, 'cost_price') || $this->absent($row, 'profit_percentage')) {
            return null;
        }

        $variation = new ProductsVariation();
        foreach (['cost_price', 'profit_percentage', 'unit_amount'] as $column) {
            $variation->{$column} = $this->cast($row[$column] ?? null, self::VARIATION_COLUMNS[$column]);
        }

        return $variation->priceFromCost();
    }

    private function cast($value, string $type)
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'decimal' => round((float) $value, 3),
            'bool' => in_array(strtolower((string) $value), self::YES, true) ? 1 : 0,
            default => $value,
        };
    }

    private function same($old, $new, string $type): bool
    {
        if ($old === null || $new === null) {
            return $old === $new;
        }

        return match ($type) {
            'float', 'decimal' => abs((float) $old - (float) $new) < 0.0001,
            'int', 'bool' => (int) $old === (int) $new,
            default => (string) $old === (string) $new,
        };
    }
}
