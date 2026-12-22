<?php

namespace App\Http\Middleware;

use App\Services\Cms\AdminTwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Binds every CMS session to its admin's second-factor state, as BindAdminSessionToPassword binds it
 * to the password. A reset, a new device, regenerated codes or a used recovery code changes the stamp
 * and ends every other session. It also makes useless any login that did not go through the
 * two-step controller (a vendor route winning under a route cache, a session from before deploy).
 */
class EnforceAdminTwoFactor
{
    public function handle(Request $request, Closure $next)
    {
        $service = app(AdminTwoFactorService::class);
        $guard = Auth::guard('admin');

        if (! $service->enabled() || ! $request->hasSession() || ! $request->session()->has($guard->getName())) {
            return $next($request);
        }

        $admin = $guard->user();
        if (! $admin) {
            return $next($request);
        }

        $stored = $request->session()->get('admin_2fa_stamp');
        $mustHaveFactor = $service->enforced() && ! $service->isEnrolled($admin);

        if ($mustHaveFactor || ! is_string($stored) || ! hash_equals($service->stamp($admin), $stored)) {
            $guard->logout();
            $request->session()->forget('admin_2fa_stamp');
        }

        return $next($request);
    }
}
