<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** A slug another record already has gets "-2", "-3"… : the column is unique and the vendor save does not check it. */
final class CmsSlug
{
    private const MAX = 191;

    public static function free(string $table, string $slug, ?int $ignoreId = null): string
    {
        $slug = mb_substr($slug, 0, self::MAX);
        $candidate = $slug;

        // Read from the table, because a draft or a deleted row holds its slug too.
        for ($n = 2; DB::table($table)->where('slug', $candidate)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists(); $n++) {
            $suffix = '-' . $n;
            $candidate = mb_substr($slug, 0, self::MAX - strlen($suffix)) . $suffix;
        }

        return $candidate;
    }
}
