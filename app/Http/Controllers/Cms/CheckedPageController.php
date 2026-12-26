<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Services\Cms\VariationPricing;
use App\Support\CmsEmail;
use App\Support\CmsSlug;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The vendor save of a plain page, with the checks its schema cannot express: a slug that is
 * already used, an address that is not one, a rate out of range. Without them the save was a
 * server error or was accepted. Which pages come here is decided in routes/cms.php.
 */
class CheckedPageController extends Controller
{
    /** The slug is part of a link, so a name used twice gets a suffix instead of a refusal. */
    private const SLUGGED = ['categories', 'subcategories', 'user-types', 'credits-types'];

    /** decimal(20,4): the smallest rate that is not stored as zero. */
    private const MIN_RATE = 0.0001;

    private const MAX_RATE = 100000000;

    public function __construct(private CmsPageController $cms)
    {
    }

    public function store(Request $request, string $route)
    {
        $this->check($request, CmsPage::where('route', $route)->firstOrFail(), null);

        return $this->cms->store($request, $route);
    }

    public function update(Request $request, $id, string $route)
    {
        $this->check($request, CmsPage::where('route', $route)->firstOrFail(), (int) $id);

        return $this->cms->update($request, $id, $route);
    }

    private function check(Request $request, CmsPage $page, ?int $id): void
    {
        $stored = $id ? DB::table($page->database_table)->find($id) : null;

        if (in_array($page->route, self::SLUGGED, true)) {
            $this->freeSlug($request, $page->database_table, $stored);
        }

        match ($page->route) {
            'seo-pages' => $stored ?: $request->validate(['slug' => ['required', 'string', 'max:191', Rule::unique($page->database_table)]]),
            'contact-details' => $request->validate(['email' => CmsEmail::rules($request->input('email'), $stored->email ?? null)]),
            'product-price-variations' => $this->onePricePerUserType($request, $id),
            'fixed-settings' => $this->checkSettings($request, $stored),
            // An int column: a number with its country code does not fit and was a server error.
            'homepage-settings' => $request->validate(['whatsapp_number' => ['nullable', 'integer', 'between:0,2147483647']], [
                'whatsapp_number.between' => 'Enter this number without its country code (at most 9 digits).',
            ]),
            default => null,
        };

        if ($stored) {
            $this->keepHiddenTexts($request, $page, $id);
        }
    }

    private function freeSlug(Request $request, string $table, ?object $stored): void
    {
        $slug = $request->input('slug');

        if (is_string($slug) && $slug !== '') {
            $request->merge(['slug' => CmsSlug::free($table, $slug, $stored->id ?? null)]);
        } elseif ($stored) {
            $request->merge(['slug' => $stored->slug]);
        }
    }

    private function onePricePerUserType(Request $request, ?int $id): void
    {
        $taken = DB::table('product_price_variations')
            ->where('products_variations_id', $request->input('products_variations_id'))
            ->where('user_types_id', $request->input('user_types_id'))
            ->when($id, fn ($query) => $query->where('id', '!=', $id))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['user_types_id' => 'This variation already has a price for this user type. Change that one instead.']);
        }
    }

    private function checkSettings(Request $request, ?object $stored): void
    {
        $rate = ['nullable', 'numeric', 'min:' . self::MIN_RATE, 'max:' . self::MAX_RATE];

        $request->validate([
            // Stored with three decimals, so -99.9999 would be saved as -100 and sell for nothing.
            'default_profit_percentage' => ['required', 'numeric', 'min:-99.999', 'max:' . VariationPricing::MAX_PROFIT],
            'lbp_per_usd' => $rate,
            'usharez_lbp_per_usd' => $rate,
            'report_lbp_per_usd' => $rate,
            'admin_email' => CmsEmail::rules($request->input('admin_email'), $stored->admin_email ?? null),
            'company_email' => CmsEmail::rules($request->input('company_email'), $stored->company_email ?? null),
        ], [
            'default_profit_percentage.min' => 'The default profit must be above -100%.',
            'lbp_per_usd.min' => 'An exchange rate must be above 0. Leave it empty if you do not use it.',
            'usharez_lbp_per_usd.min' => 'An exchange rate must be above 0. Leave it empty if you do not use it.',
            'report_lbp_per_usd.min' => 'An exchange rate must be above 0. Leave it empty if you do not use it.',
        ]);
    }

    /** The vendor writes every translatable field, hidden ones too, so a field the form leaves out would be emptied. */
    private function keepHiddenTexts(Request $request, CmsPage $page, int $id): void
    {
        $hidden = array_column(array_filter(json_decode((string) $page->translatable_fields, true) ?: [], fn ($field) => !empty($field['hide_edit'])), 'name');
        if (!$hidden) {
            return;
        }

        $record = ('App\\' . $page->model_name)::withoutGlobalScope('cms_draft_flag')->findOrFail($id);
        foreach ($record->translations as $translation) {
            $request->merge([$translation->locale => $translation->only($hidden) + (array) $request->input($translation->locale)]);
        }
    }
}
