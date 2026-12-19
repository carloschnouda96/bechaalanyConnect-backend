<?php

namespace App\Http\Middleware;

use App\Services\Catalog\CatalogAudience;
use Closure;
use Illuminate\Http\Request;

/**
 * The storefront catalog routes are public, yet what they return depends on who asks: an admin
 * can restrict a product or a variation to some user types. This looks at the bearer token
 * without requiring one (a missing, invalid or expired token is a guest, never a 401) and
 * leaves the audience on the request for the controllers.
 *
 * Responses vary by caller, so they must never be shared from a cache.
 */
class ResolveCatalogAudience
{
    public function handle(Request $request, Closure $next)
    {
        $request->attributes->set(CatalogAudience::REQUEST_ATTRIBUTE, CatalogAudience::fromRequest($request));

        $response = $next($request);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Vary', 'Authorization');

        return $response;
    }
}
