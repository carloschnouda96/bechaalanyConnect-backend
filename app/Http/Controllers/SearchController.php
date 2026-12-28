<?php

namespace App\Http\Controllers;

use App\Product;
use App\Services\Catalog\CatalogAudience;
use App\Services\Catalog\FromPrice;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    /** Hard ceiling on rows returned, regardless of what the caller asks for. */
    private const MAX_RESULTS = 50;

    /** Each word adds its own set of subqueries. */
    private const MAX_WORDS = 6;

    /** From this length a word also matches a name that is written with spaces. */
    private const JOINED_NAME_MIN_LENGTH = 5;

    /**
     * Product search.
     *
     * Every word must appear in the name of the product, its subcategory or its category, in
     * any language: customers type "free fire diamonds" or "alfa" for names the catalog splits
     * across levels, and an Arabic page must still find products named only in English.
     * Products whose own name holds the whole phrase come first.
     *
     * LIKE wildcards in the term are escaped, and only products this viewer can buy are listed.
     */
    public function index($locale, Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_RESULTS],
        ]);

        $limit = min((int) ($validated['limit'] ?? 20), self::MAX_RESULTS);
        $audience = CatalogAudience::fromRequest($request);

        $like = fn (string $text) => '%' . addcslashes($text, '%_\\') . '%';
        $words = array_slice(array_unique(array_filter(preg_split('/\s+/u', trim($validated['name'])) ?: [], 'strlen')), 0, self::MAX_WORDS);

        // Not valid text: nothing can match, and no words would list the whole catalogue.
        if ($words === []) {
            return response()->json([]);
        }

        $query = Product::listableFor($audience);

        foreach ($words as $word) {
            // "playstation" must find "Play Station". Not for short words: joined names contain
            // too many of them by accident ("pin" in "top in").
            $holds = fn (string $column) => fn ($q) => mb_strlen($word) >= self::JOINED_NAME_MIN_LENGTH
                ? $q->whereRaw("REPLACE({$column}, ' ', '') LIKE ?", [$like($word)])
                : $q->where($column, 'like', $like($word));

            $query->where(fn ($any) => $any
                ->whereHas('translations', $holds('name'))
                ->orWhereHas('subcategory.translations', $holds('title'))
                ->orWhereHas('subcategory.category.translations', $holds('title')));
        }

        $products = $query
            ->with(Product::textRelations())
            ->orderByRaw(
                'EXISTS (SELECT 1 FROM products_translations pt WHERE pt.product_id = products.id AND pt.name LIKE ?) DESC',
                [$like(trim($validated['name']))]
            )
            ->orderBy('ht_pos')
            ->limit($limit)
            ->get();

        FromPrice::attach($products, $audience);

        return response()->json($products);
    }
}
