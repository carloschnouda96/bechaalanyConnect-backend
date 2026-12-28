<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Parameters that are always one value. Sent as a list (`page[]=1`, `current_password[]=x`)
 * they reached string casts, the paginator and the vendor CMS list, and each answered 500,
 * some with an empty body. A list where one value belongs is dropped, as if it was not sent,
 * so the route's own "required" or default answers.
 */
class SingleValueParameters
{
    private const KEYS = [
        'page', 'per_page', 'sort_by', 'sort_by_direction', 'custom_search', 'search', 'q', 'path',
        'client_order_id', 'status', 'current_password', 'new_password',
        'device_token', 'challenge', 'code', 'token', 'id_token',
    ];
    // `email` and `password` are left alone: the sign-in routes already refuse a list with a 422.


    public function handle(Request $request, Closure $next)
    {
        $bags = [$request->query, $request->request];
        if ($request->isJson()) {
            $bags[] = $request->json();
        }

        foreach ($bags as $bag) {
            foreach (self::KEYS as $key) {
                if (! $bag->has($key)) {
                    continue;
                }
                $value = $bag->all()[$key];

                if (is_array($value) || ! $this->acceptable($key, $value)) {
                    $bag->remove($key);
                }
            }
        }

        return $next($request);
    }

    /** Paging and sorting values the paginator and the vendor list cannot take. */
    private function acceptable(string $key, $value): bool
    {
        return match ($key) {
            'page' => ctype_digit((string) $value) && (int) $value >= 1,
            'per_page' => ctype_digit((string) $value) && (int) $value >= 1 && (int) $value <= 500,
            'sort_by_direction' => in_array(strtolower((string) $value), ['asc', 'desc'], true),
            default => true,
        };
    }
}
