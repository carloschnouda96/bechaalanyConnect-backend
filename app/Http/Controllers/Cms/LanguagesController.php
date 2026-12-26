<?php

namespace App\Http\Controllers\Cms;

use Hellotreedigital\Cms\Controllers\LanguaguesController;
use Hellotreedigital\Cms\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The vendor form, without the change that takes the site down: the storefront routes, the API
 * and every translation row are keyed by the slugs `en` and `ar`. Adding and deleting are refused
 * by LockedCmsActionController.
 */
class LanguagesController extends LanguaguesController
{
    public function update(Request $request, $id)
    {
        $request->validate([
            'slug' => ['required', Rule::in([Language::findOrFail($id)->slug])],
            'direction' => ['required', Rule::in(['ltr', 'rtl'])],
        ], [
            'slug.in' => 'The slug cannot be changed: the website, the API and every translation depend on it.',
        ]);

        return parent::update($request, $id);
    }
}
