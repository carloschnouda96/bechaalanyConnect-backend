<?php

namespace App\Services\Catalog;

use App\Product;
use App\ProductsVariation;
use App\Services\Orders\AmountPricing;
use Illuminate\Support\Collection;

/**
 * The "From $X" on a product card: the least this viewer can pay for an option they can buy.
 *
 * `from_price` is their own tier price where they have one, else the public price. For a product
 * sold only by typed quantity (coins, followers) it is the price of `from_price_unit` units, as
 * the product page quotes it. Options themselves, costs and other tiers' prices never ship.
 */
final class FromPrice
{
    /** @param Collection<int, Product> $products */
    public static function attach(Collection $products, CatalogAudience $audience): void
    {
        if ($products->isEmpty()) {
            return;
        }

        $byId = $products->keyBy('id');

        $variations = ProductsVariation::query()
            ->where('is_active', 1)
            ->where(fn ($q) => $q->whereNull('supplier_status')->orWhere('supplier_status', Product::SUPPLIER_AVAILABLE))
            ->visibleToVariation($audience)
            ->whereIn('product_id', $byId->keys())
            ->with(ProductsVariation::ownTierPrices($audience))
            ->get()
            // Set, not loaded: isProrated() and the quantity bounds read the parent product.
            ->each(fn (ProductsVariation $variation) => $variation->setRelation('product', $byId->get($variation->product_id)))
            ->groupBy('product_id');

        foreach ($products as $product) {
            $best = self::cheapest($variations->get($product->id, collect()));

            $product->setAttribute('from_price', $best['price'] ?? null);
            $product->setAttribute('from_price_unit', $best['unit'] ?? null);
            $product->setAttribute('from_price_unit_label', $best['label'] ?? null);
        }
    }

    /** @return array{price: float, unit: int|null, label: string|null}|null */
    private static function cheapest(Collection $variations): ?array
    {
        $fixed = null;
        $counter = null;

        foreach ($variations as $variation) {
            $own = $variation->priceVariations->first();
            $price = (float) ($own ? $own->price : $variation->price);

            // A "type any amount" row is charged from the fixed rows beside it, never its own price.
            if ($price <= 0 || AmountPricing::spec($variation) !== null) {
                continue;
            }

            if ($variation->isCustomAmount()) {
                $unit = $variation->pricingUnit();
                if ($counter === null || $price / $unit < $counter['price'] / $counter['unit']) {
                    $counter = ['price' => $price, 'unit' => $unit, 'label' => $variation->unit_label ?: null];
                }

                continue;
            }

            $quantity = $variation->minOrderQuantity();
            $total = $variation->isProrated()
                ? ProductsVariation::coinTotal($price, $quantity, $variation->pricingUnit())
                : round($price * $quantity, 3);

            if ($fixed === null || $total < $fixed['price']) {
                $fixed = ['price' => $total, 'unit' => null, 'label' => null];
            }
        }

        return $fixed ?? $counter;
    }
}
