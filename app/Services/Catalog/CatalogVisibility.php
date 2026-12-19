<?php

namespace App\Services\Catalog;

use App\UserType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one write path for "who can see this product / variation". The storefront reads the
 * same four tables through the `visibleTo()` scopes; nothing else writes them.
 *
 * An audience is `['public' => bool, 'types' => int[]]`, or null for "everyone" (which deletes
 * the restriction; the foreign-key cascade removes its allow rows).
 */
class CatalogVisibility
{
    public const PRODUCT = 'product';
    public const VARIATION = 'variation';

    private const TABLES = [
        self::PRODUCT => ['table' => 'product_visibility', 'pivot' => 'product_visibility_user_types', 'key' => 'product_id'],
        self::VARIATION => ['table' => 'variation_visibility', 'pivot' => 'variation_visibility_user_types', 'key' => 'products_variations_id'],
    ];

    /** @return array{public:bool,types:int[]}|null  null = visible to everyone */
    public function get(string $kind, int $id): ?array
    {
        $t = self::TABLES[$kind];
        $row = DB::table($t['table'])->where($t['key'], $id)->first();

        if (!$row) {
            return null;
        }

        return [
            'public' => (bool) $row->public,
            'types' => DB::table($t['pivot'])->where($t['key'], $id)->orderBy('user_types_id')->pluck('user_types_id')->map(fn ($v) => (int) $v)->all(),
        ];
    }

    /**
     * Every restriction among the given ids in two queries, for badges on a list.
     *
     * @param int[] $ids
     * @return array<int, array{public:bool,types:int[]}>  keyed by id; absent = everyone
     */
    public function many(string $kind, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $t = self::TABLES[$kind];
        $out = [];

        foreach (DB::table($t['table'])->whereIn($t['key'], $ids)->get() as $row) {
            $out[(int) $row->{$t['key']}] = ['public' => (bool) $row->public, 'types' => []];
        }
        foreach (DB::table($t['pivot'])->whereIn($t['key'], $ids)->orderBy('user_types_id')->get() as $row) {
            $out[(int) $row->{$t['key']}]['types'][] = (int) $row->user_types_id;
        }

        return $out;
    }

    /**
     * @param array{public?:bool,types?:array<int|string>}|null $audience  null = everyone
     * @throws ValidationException when the audience is empty or names a user type that does not exist
     */
    public function set(string $kind, int $id, ?array $audience): void
    {
        $t = self::TABLES[$kind];

        if ($audience === null) {
            DB::table($t['table'])->where($t['key'], $id)->delete();

            return;
        }

        $public = (bool) ($audience['public'] ?? false);
        $types = array_values(array_unique(array_map('intval', (array) ($audience['types'] ?? []))));

        if (!$public && $types === []) {
            // Hiding something from everyone is what "Active" is for; an empty allow-list
            // would also read, on the next edit, as if it were still public.
            throw ValidationException::withMessages([
                'audience' => ['Choose at least one audience, or leave it visible to everyone. To hide it from everyone, switch it off with Active.'],
            ]);
        }

        if ($types !== [] && UserType::whereIn('id', $types)->count() !== count($types)) {
            throw ValidationException::withMessages(['audience' => ['One of the chosen user types does not exist.']]);
        }

        DB::transaction(function () use ($t, $id, $public, $types) {
            $exists = DB::table($t['table'])->where($t['key'], $id)->lockForUpdate()->exists();

            if ($exists) {
                DB::table($t['table'])->where($t['key'], $id)->update(['public' => $public, 'updated_at' => now()]);
            } else {
                DB::table($t['table'])->insert([$t['key'] => $id, 'public' => $public, 'created_at' => now(), 'updated_at' => now()]);
            }

            DB::table($t['pivot'])->where($t['key'], $id)->delete();

            if ($types !== []) {
                DB::table($t['pivot'])->insert(array_map(fn ($typeId) => [$t['key'] => $id, 'user_types_id' => $typeId], $types));
            }
        });
    }

    /**
     * A short phrase for a badge: "Everyone", "Guests, vip1", …
     *
     * @param array{public:bool,types:int[]}|null $audience
     * @param array<int,string> $typeNames  user type id => title
     */
    public static function describe(?array $audience, array $typeNames): string
    {
        if ($audience === null) {
            return 'Everyone';
        }

        $parts = [];
        if ($audience['public']) {
            $parts[] = 'Guests & no type';
        }
        foreach ($audience['types'] as $id) {
            $parts[] = $typeNames[$id] ?? "type #{$id}";
        }

        return implode(', ', $parts);
    }
}
