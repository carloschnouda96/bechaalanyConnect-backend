<?php

namespace App\Services\Orders;

use App\Models\User;
use App\ProductsVariation;
use App\Services\Catalog\CatalogAudience;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;

/**
 * Price and cost of a "type any amount" variation (Alfa / touch credit from U-Manage).
 *
 * The supplier prices only the small amounts ($0.50 to $3) and delivers a bigger one as
 * several transfers of at most `chunk` dollars, each charged at its own listed price:
 * $5.50 is $3 + $2.50. So the counter has no price of its own. It adds up the prices of the
 * fixed-amount variations beside it (`sms-credit:alfa:3`, `sms-credit:alfa:2.5`), which keeps
 * one place to set a price and makes user-type prices apply by themselves.
 *
 * A fixed amount that staff switched off still prices the counter: hiding the quotas and
 * selling only the counter is a valid setup. One the supplier withdrew, or without a price,
 * makes the amounts that need it unavailable.
 *
 * Amounts are handled in cents; the order keeps quantity 1 and stores the amount in its
 * `recipient_inputs` snapshot.
 */
final class AmountPricing
{
    /** The declared amount input, or null when this variation is not a counter. */
    public static function spec(ProductsVariation $variation): ?InputSpec
    {
        if (!is_array($variation->input_fields)) {
            return null;
        }

        foreach (RecipientInputs::for($variation) as $spec) {
            if ($spec->kind === InputKind::AMOUNT) {
                return $spec;
            }
        }

        return null;
    }

    /** What the customer pays for `$cents`, or null when a part of it has no price. */
    public static function totalFor(ProductsVariation $variation, User $user, int $cents): ?float
    {
        return self::sum($variation, $cents, fn (ProductsVariation $piece) => OrderPlacement::unitPriceFor($piece, $user));
    }

    /** What the supplier charges us for `$cents`, or null when a part has no recorded cost. */
    public static function costFor(ProductsVariation $variation, int $cents): ?float
    {
        $cost = self::sum($variation, $cents, fn (ProductsVariation $piece) => (float) ($piece->cost_price ?? $piece->external_price));

        return $cost === null ? null : round($cost, 6);
    }

    /**
     * The viewer's own price of every single transfer, keyed by amount ("2.5" => 3.017), so the
     * storefront can show a live total. Display only: totalFor() is what is charged.
     *
     * @return array<string,float>
     */
    public static function priceTable(ProductsVariation $variation, CatalogAudience $audience): array
    {
        if (self::spec($variation) === null) {
            return [];
        }

        return self::pieces($variation, $audience)
            ->map(function (ProductsVariation $piece) {
                // Only the viewer's own tier row was loaded, so any row present is theirs.
                $own = $piece->priceVariations->first();

                return round((float) ($own ? $own->price : $piece->price), 3);
            })
            ->filter(fn (float $price) => $price > 0)
            ->all();
    }

    /**
     * The transfers an amount is sent as, biggest first, in cents.
     *
     * @return int[]
     */
    public static function split(int $cents, int $chunk): array
    {
        $parts = $chunk > 0 ? array_fill(0, intdiv($cents, $chunk), $chunk) : [];
        $rest = $chunk > 0 ? $cents % $chunk : $cents;

        return $rest > 0 ? [...$parts, $rest] : $parts;
    }

    /** "٥٫٥" / "5,5" / "$5.50" → 550. Null when it is not a plain amount. */
    public static function toCents(string $raw): ?int
    {
        $text = str_replace(['٫', ',', '$', ' '], ['.', '.', '', ''], PhoneNumber::foldDigits(trim($raw)));

        return preg_match('/^(\d{1,5})(?:\.(\d{1,2}))?$/', $text, $m)
            ? (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0')
            : null;
    }

    /** 550 → "5.5", the way the supplier writes an amount. */
    public static function format(int $cents): string
    {
        return rtrim(rtrim(number_format($cents / 100, 2, '.', ''), '0'), '.');
    }

    private static function sum(ProductsVariation $variation, int $cents, \Closure $price): ?float
    {
        $spec = self::spec($variation);
        if ($spec === null || $cents <= 0) {
            return null;
        }

        $pieces = self::pieces($variation);
        $total = 0.0;

        foreach (self::split($cents, self::rangeCents($spec, 'chunk')) as $part) {
            $piece = $pieces->get(self::format($part));
            $value = $piece ? $price($piece) : 0.0;
            // A zero would give that part away, so it means "not for sale", never "free".
            if ($value <= 0) {
                return null;
            }
            $total += $value;
        }

        return round($total, 6);
    }

    public static function rangeCents(InputSpec $spec, string $key): int
    {
        return (int) round(((float) ($spec->range[$key] ?? 0)) * 100);
    }

    /**
     * The fixed-amount rows of the same supplier and carrier, keyed by amount.
     *
     * @return Collection<string,ProductsVariation>
     */
    private static function pieces(ProductsVariation $variation, ?CatalogAudience $audience = null): Collection
    {
        $prefix = substr((string) $variation->external_id, 0, strrpos((string) $variation->external_id, ':') + 1);
        if ($prefix === '') {
            return collect();
        }

        return ProductsVariation::where('external_source', $variation->external_source)
            ->where('external_id', 'like', addcslashes($prefix, '%_\\') . '%')
            ->where('id', '!=', $variation->id)
            ->where('supplier_status', \App\Product::SUPPLIER_AVAILABLE)
            ->with($audience ? ProductsVariation::ownTierPrices($audience) : ['priceVariations'])
            ->get()
            ->keyBy(fn (ProductsVariation $piece) => substr((string) $piece->external_id, strlen($prefix)));
    }
}
