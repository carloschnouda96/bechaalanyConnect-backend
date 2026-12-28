<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/** Which columns a CMS list can really be sorted by. */
final class CmsListSort
{
    /** @var array<string, bool> */
    private static array $known = [];

    /**
     * The vendor sorts a linked record by its display column on the linked table. A name that is
     * translated is not on that table, and the ORDER BY was a server error.
     */
    public static function offers(array $field): bool
    {
        $type = $field['form_field'] ?? null;
        if ($type !== 'select') {
            return $type !== 'select multiple';
        }

        $table = (string) ($field['form_field_additionals_1'] ?? '');
        $column = (string) ($field['form_field_additionals_2'] ?? '');

        return self::$known["$table.$column"] ??= $table !== '' && $column !== '' && Schema::hasColumn($table, $column);
    }
}
