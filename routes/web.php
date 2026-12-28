<?php

include 'cms.php';

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

/*
|--------------------------------------------------------------------------
| Throttled CMS admin login
|--------------------------------------------------------------------------
|
| The hellotree package registers POST {prefix}/login with no rate limiting, and
| CmsController::login has no lockout of its own — so the admin panel accepted
| unlimited password guesses. The `web` middleware group also ships without any
| ThrottleRequests entry, so nothing upstream capped it either.
|
| Re-registering the same method+URI here replaces the vendor's route:
| RouteCollection::addToCollections() keys on method+domain+uri, and application
| routes are registered from RouteServiceProvider's deferred `booted` callback,
| which runs after CmsServiceProvider::boot() has loaded the package routes.
|
| This must NOT live in routes/cms.php. That file's group applies the `admin`
| middleware, which only short-circuits for the route *named* `admin-login` (the
| GET form). An unauthenticated POST would be bounced back to the login form and
| signing in would become impossible.
|
| `web` is already applied to this file by RouteServiceProvider, so only the
| throttle is added here.
*/
// Two steps since task 14: the password is checked without logging in, then a second factor (or a
// forced enrolment) opens the session. The same URI, so it replaces the vendor route as before.
Route::prefix(config('hellotree.cms_route_prefix'))
    ->middleware('throttle:cms-login')
    ->post('login', 'App\Http\Controllers\Cms\AdminLoginController@login');

// The second step. No `admin` middleware, for the same reason as above: the admin is not logged in yet.
Route::prefix(config('hellotree.cms_route_prefix'))->group(function () {
    Route::get('two-factor/challenge', 'App\Http\Controllers\Cms\AdminLoginController@showChallenge')->name('admin-2fa-challenge');
    Route::get('two-factor/enrol', 'App\Http\Controllers\Cms\AdminLoginController@showEnrol')->name('admin-2fa-enrol');
    Route::middleware('throttle:cms-2fa')->group(function () {
        Route::post('two-factor/challenge', 'App\Http\Controllers\Cms\AdminLoginController@challenge');
        Route::post('two-factor/enrol', 'App\Http\Controllers\Cms\AdminLoginController@enrol');
        Route::post('two-factor/continue', 'App\Http\Controllers\Cms\AdminLoginController@continue');
    });
});

Route::get('/', function () {
    return view('welcome');
});

// Reseller API documentation (public/openapi/reseller-v1.yaml, rendered by Redoc).
Route::view('/api-docs', 'api-docs');

// Over the vendor's GET /asset: a missing or refused path is a 404, not a 500.
Route::get('/asset', 'App\Http\Controllers\Cms\CmsAssetController@show');

// Small copies of uploaded pictures. The web server answers this address itself once the copy
// exists, so only the first request arrives here. No session: the answer must be cacheable.
Route::get('storage/resized/{width}/{path}.webp', \App\Http\Controllers\ResizedImageController::class)
    ->whereNumber('width')
    ->where('path', '.*')
    ->withoutMiddleware('web')
    ->middleware('throttle:600,1');
