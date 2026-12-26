<?php

namespace App\Support;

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
 */
final class CmsRecordVersion
{
    public const FIELD = 'record_version';

    private const FIELDS = [
        'statuses_id', 'credits_applied_status', 'users_id', 'amount', 'total_price', 'quantity',
        'product_variation_id', 'recipient_user', 'recipient_phone_number',
        'external_status', 'external_order_id', 'code', 'deleted_at',
    ];

    public static function of(Model $record): string
    {
        $raw = $record->getAttributes();
        $parts = [];

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $raw)) {
                $value = $raw[$field];
                // A decimal reads back as "10.00" and an integer as "1" or 1: compare the text.
                $parts[$field] = $value === null ? null : (string) $value;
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
