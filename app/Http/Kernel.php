<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \App\Http\Middleware\SecurityHeaders::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        // A list where one value belongs (page[]=1) is dropped before it reaches a cast.
        \App\Http\Middleware\SingleValueParameters::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            // This group had no throttling at all, so every CMS admin route —
            // including POST /admin/login — was unlimited. Generous ceiling: it is
            // a backstop against saturating PHP-FPM workers, not the login limiter
            // (see throttle:cms-login in routes/web.php).
            \Illuminate\Routing\Middleware\ThrottleRequests::class . ':web',
            // Before routing reaches the vendor CMS list action, which would otherwise
            // execute any query-builder method named in ?custom_validation.
            \App\Http\Middleware\SanitizeCmsListFilters::class,
            // Ends a CMS session once its admin's password has changed.
            \App\Http\Middleware\BindAdminSessionToPassword::class,
            // Ends a CMS session once its admin's second-factor state has changed.
            \App\Http\Middleware\EnforceAdminTwoFactor::class,
            // Refuses HTML, SVG and scripts on every CMS upload route.
            \App\Http\Middleware\GuardCmsUploads::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class . ':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\RefuseVendorCmsApi::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        // Strict: reads the {locale} URL segment, 404s on an unknown one.
        'locale' => \App\Http\Middleware\LocaleMiddleware::class,
        // Lenient: for routes with no {locale} segment — reads ?lang / Accept-Language.
        'locale.header' => \App\Http\Middleware\ResolveRequestLocale::class,
        // Reseller API key (/api/v1/*) — see AuthenticateApiKey.
        'api.key' => \App\Http\Middleware\AuthenticateApiKey::class,
        'catalog.audience' => \App\Http\Middleware\ResolveCatalogAudience::class,


    ];
}
