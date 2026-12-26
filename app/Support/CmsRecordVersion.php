<?php

namespace App\Support;

use App\ProductsVariation;
use Illuminate\Database\Eloquent\Model;

/**
 * What a CMS edit form was looking at when it was opened.
 *
 * The vendor save writes back every field the form loaded. A form left open while the record
 * moved (a colleague rejected it, the supplier delivered the code) would put the old status and
 * an empty code back. The form posts this value as `record_version` and the save is refused when
 * the record no longer matches it.
 *
 * Only the fields a stale write can damage are covered. `updated_at` is deliberately left out:
 * the status poll touches the row every few minutes without changing anything staff decide on.
 * For the same reason what the hourly supplier sync writes (cost, stock, a price that follows the
 * cost) and a customer's balance are left out: they would refuse nearly every save.
 */
final class CmsRecordVersion
{
    public const FIELD = 'record_version';

    /** Orders and top-ups. */
    private const FIELDS = [
        'statuses_id', 'credits_applied_status', 'users_id', 'amount', 'total_price', 'quantity',
        'product_variation_id', 'recipient_user', 'recipient_phone_number',
        'external_status', 'external_order_id', 'code', 'deleted_at',
    ];

    private const FIELDS_OF = [
        'products' => ['slug', 'subcategory_id', 'product_type_id', 'is_active', 'manual_subcategory'],
        'products_variations' => [
            'slug', 'product_id', 'is_active', 'profit_percentage', 'manual_price', 'manual_product',
            'unit_amount', 'min_quantity', 'max_quantity',
        ],
        'users' => [
            'username', 'email', 'phone_number', 'email_verified', 'country', 'user_types_id',
            'business_name', 'business_location', 'api_enabled', 'deleted_at',
        ],
    ];

    /** @return string[] */
    private static function fields(Model $record): array
    {
        $fields = self::FIELDS_OF[$record->getTable()] ?? self::FIELDS;

        if ($record instanceof ProductsVariation) {
            $isSupplier = filled($record->supplierSource());
            if (!$isSupplier) {
                $fields[] = 'cost_price';
            }
            if (!$isSupplier || $record->manual_price) {
                $fields[] = 'price';
            }
        }

        return $fields;
    }

    public static function of(Model $record): string
    {
        $raw = $record->getAttributes();
        $parts = [];

        foreach (self::fields($record) as $field) {
            if (array_key_exists($field, $raw)) {
                $value = $raw[$field];
                // A decimal reads back as "10.00" and an integer as "1" or 1: compare the text.
                $parts[$field] = $value === null ? null : (string) $value;
            }
        }

        // Names and descriptions, which the form writes back too.
        if (isset(self::FIELDS_OF[$record->getTable()]) && isset($record->translatedAttributes)) {
            foreach ($record->translations()->orderBy('locale')->get() as $translation) {
                $parts[$translation->locale] = $translation->only($record->translatedAttributes);
            }
        }

        return substr(hash('sha256', $record->getTable() . '|' . $record->getKey() . '|' . json_encode($parts)), 0, 32);
    }

    /** True when the form says which version it loaded and the record has moved since. */
    public static function isStale(?string $posted, Model $current): bool
    {
        return filled($posted) && !hash_equals(self::of($current), (string) $posted);
    }

    public const MESSAGE = 'This record changed after you opened it (a colleague or the supplier updated it). Nothing was saved. Reload the page to see it as it is now, then make your change again.';
}
