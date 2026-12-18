<?php

namespace App\Validation;

use App\Http\Middleware\GuardCmsUploads;
use Illuminate\Validation\Validator;

/**
 * Lets the vendor CMS `image` rule accept a vetted SVG.
 *
 * The hellotree CMS validates every image field with a bare `image` rule, which
 * Laravel refuses SVG under unless `allow_svg` is given, and that rule lives in vendor
 * code. `allow_svg` is added here only for a request on which GuardCmsUploads found
 * every SVG to be a plain drawing (App\Support\SafeSvg). Every other request, the
 * storefront's KYC and receipt uploads included, keeps Laravel's rule unchanged.
 */
class CmsValidator extends Validator
{
    public function validateImage($attribute, $value, $parameters = [])
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($request?->attributes->get(GuardCmsUploads::SVG_VETTED) === true) {
            $parameters = array_merge((array) $parameters, ['allow_svg']);
        }

        return parent::validateImage($attribute, $value, $parameters);
    }
}
