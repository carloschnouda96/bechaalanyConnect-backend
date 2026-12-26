<?php

use App\Http\Controllers\AboutController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\GeneralController;
use App\Http\Controllers\HomepageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\auth\RegisteredUserController;
use App\Http\Controllers\auth\SocialiteController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CreditsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SubcategoryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ApiKeysController;
use App\Http\Controllers\Reseller\ResellerApiController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/



// Google Login
//
// The server-side Socialite redirect flow is DISABLED on purpose. It ended with
//     redirect(front_url . "/oauth-success?token=$token")
// which (a) puts a live Sanctum token in a URL, where it leaks through the Referer
// header, browser history and every proxy/access log in the path, and (b) pointed at
// /oauth-success, a page that does not exist in the frontend — so it could not have
// been in working use. Google sign-in goes through NextAuth, which calls
// /auth/google-sync below. SocialiteController::redirect/callback are left in place
// so this is reversible; if the redirect flow is ever needed, hand back a one-time
// exchange code rather than the token itself.
//
// Route::get('signin-with-google', [SocialiteController::class, 'redirect'])->name('redirect');
// Route::get('callback', [SocialiteController::class, 'callback'])->name('callback');

// Exchanges a verified Google ID token for a Sanctum token. Throttled as an auth
// endpoint: it is unauthenticated and can create accounts.
Route::post('/auth/google-sync', [SocialiteController::class, 'syncUser'])
    ->middleware(['throttle:auth', 'locale.header']);

//Register Routes
Route::post('/register', [RegisteredUserController::class, 'store'])
    ->middleware(['throttle:auth-mail', 'locale.header']);

//Email Verification Routes
Route::post('/verify-email', [RegisteredUserController::class, 'verifyEmail'])
    ->middleware(['throttle:auth', 'locale.header']);
Route::post('/resend-verification-code', [RegisteredUserController::class, 'verifyEmailSendNewCode'])
    ->middleware(['throttle:auth-mail', 'locale.header']);

//Contact Form Routes
Route::post('/contact-form-submit', [ContactController::class, 'submit'])
    ->middleware(['throttle:contact', 'locale.header']);

// Cron entrypoints for the URL-based production scheduler (hit by wget from the
// host cron panel). Run every enabled supplier in-process. Optionally guarded by
// CRON_TOKEN (?token=…). Recommended: sync hourly, check-orders every 5 min.
// Payment receipts moved off the public disk — they are bank/wallet screenshots
// showing the customer's name, account number and transfer reference, and were
// being served unauthenticated from public/storage/receipts/.
//
// This route is signed rather than auth:sanctum-protected because the frontend
// renders the receipt in an <img src> (paymentRow.tsx), and an <img> cannot carry
// an Authorization header. A short-lived signature is generated only while
// serialising a transfer the requesting user owns (CreditsTransfer::getFullPathAttribute),
// so a valid URL never reaches anyone else, and it stops working after 30 minutes.
Route::get('/credits-receipt/{id}', [CreditsController::class, 'receipt'])
    ->whereNumber('id')
    ->middleware('signed')
    ->name('credits.receipt');

// The addresses in the storefront's sitemap.xml (guest catalog only).
Route::get('/sitemap', \App\Http\Controllers\SitemapController::class);

Route::get('/cron/suppliers/sync', [CronController::class, 'suppliersSync'])
    ->middleware('throttle:cron');
Route::get('/cron/suppliers/check-orders', [CronController::class, 'suppliersCheckOrders'])
    ->middleware('throttle:cron');

// Drains queued jobs (supplier fulfillment). Required once QUEUE_CONNECTION is
// moved off `sync`, since this host runs cron over HTTP rather than a shell
// crontab and has no supervisor to keep `queue:work` alive. Run every minute.
Route::get('/cron/queue/work', [CronController::class, 'queueWork'])
    ->middleware('throttle:cron');

// Nightly audit: does every user balance still equal the sum of their ledger?
// Returns 409 when it does not, so the host's cron monitor surfaces it.
Route::get('/cron/credits/reconcile', [CronController::class, 'reconcileCredits'])
    ->middleware('throttle:cron');

// Reseller API — other stores buying through an API key (public/openapi/reseller-v1.yaml).
//
// Registered BEFORE every `{locale}` group: `/v1/products` has the same shape as
// `/{locale}/products`, and Laravel matches in registration order, so a later
// registration would be swallowed by the locale wildcard and 404.
Route::prefix('v1')->middleware(['api.key', 'locale.header', 'throttle:reseller'])->group(function () {
    Route::get('/balance', [ResellerApiController::class, 'balance']);
    Route::get('/products', [ResellerApiController::class, 'products']);
    Route::get('/products/{variation}', [ResellerApiController::class, 'product'])->whereNumber('variation');
    Route::get('/orders', [ResellerApiController::class, 'orders']);
    Route::post('/orders', [ResellerApiController::class, 'placeOrder'])->middleware('throttle:reseller-write');
    Route::get('/orders/{order}', [ResellerApiController::class, 'order'])->whereNumber('order');
});

// Authenticated user routes.
//
// `locale.header` is what makes these answer in the caller's language: none of them
// carry a {locale} segment, so LocaleMiddleware never runs and every response
// message here used to be English. The frontend sends Accept-Language on every
// request (src/utils/api.ts).
Route::middleware(['auth:sanctum', 'locale.header'])->group(function () {

    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Reseller API keys (/account-dashboard/api-keys). Creating one needs the
    // admin's users.api_enabled switch; listing and revoking always work.
    Route::get('/user/api-keys', [ApiKeysController::class, 'index']);
    Route::post('/user/api-keys', [ApiKeysController::class, 'store'])->middleware('throttle:write');
    Route::delete('/user/api-keys/{id}', [ApiKeysController::class, 'destroy'])->whereNumber('id');

    // Reseller order-status webhook: one endpoint per user. Same api_enabled rule
    // as creating a key; removing it always works.
    Route::put('/user/api-webhook', [ApiKeysController::class, 'saveWebhook'])->middleware('throttle:write');
    Route::post('/user/api-webhook/rotate-secret', [ApiKeysController::class, 'rotateWebhookSecret'])->middleware('throttle:write');
    Route::post('/user/api-webhook/test', [ApiKeysController::class, 'testWebhook'])->middleware('throttle:write');
    Route::delete('/user/api-webhook', [ApiKeysController::class, 'deleteWebhook']);

    // ORDER MATTERS. `delete-read` is a literal segment and must be registered
    // BEFORE the `{id}` wildcard: Laravel matches in registration order, so with
    // `{id}` first, DELETE /user/notifications/delete-read bound to
    // deleteNotification('delete-read') and always returned 404 — the frontend's
    // "Delete Read" button could never have worked. The whereNumber constraint below
    // makes the ordering explicit rather than incidental.
    Route::delete('/user/notifications/delete-read', [NotificationController::class, 'deleteAllRead']);

    // Delete single notification
    Route::delete('/user/notifications/{id}', [NotificationController::class, 'deleteNotification'])
        ->whereNumber('id');

    //Save Transfered User Transfer Credit Request
    Route::post('/transfer-credit-request', [CreditsController::class, 'transferCreditRequest'])
        ->middleware('throttle:uploads');

    // Same ordering rule: literal segments before the wildcard.
    Route::post('/user/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

    Route::post('/user/notifications/{id}/acknowledge', [NotificationController::class, 'acknowledgeNotification'])
        ->whereNumber('id');

    // Mark a specific notification as read. This route already existed but pointed at
    // a method that was never written, so every call 500'd.
    Route::post('/user/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
        ->whereNumber('id');
});

// Locale-aware auth routes (duplicate endpoints with {locale} prefix so models translate correctly)
Route::middleware('locale')->prefix('{locale}')->group(function () {
    // Login with locale
    Route::post('/login', [SessionController::class, 'store'])
        ->middleware('throttle:auth');

    // Second step of a sign-in when the account has two-factor on.
    Route::post('/two-factor/challenge', [\App\Http\Controllers\TwoFactorChallengeController::class, 'store'])
        ->middleware('throttle:auth');
});

Route::middleware('auth:sanctum', 'locale')->prefix('{locale}')->group(function () {

    //Save Order Route (authenticated; price computed server-side)
    Route::post('/save-order', [OrderController::class, 'saveOrder'])
        ->middleware('throttle:write');

    //KYC document submission (ID front/back + selfie)
    Route::post('/kyc/submit', [\App\Http\Controllers\KycController::class, 'submit'])
        ->middleware('throttle:uploads');

    //Get User Orders
    Route::get('/user/orders', [OrderController::class, 'getUserOrders']);

    // One order, scoped to its owner (404, not 403, if it isn't theirs — see
    // OrderController::getUserOrder). Backs the order status page's poll-while-pending.
    Route::get('/user/orders/{id}', [OrderController::class, 'getUserOrder'])->whereNumber('id');
    // Quota package usage for an approved usharez order (null for any other order).
    Route::get('/user/orders/{id}/usage', [OrderController::class, 'getOrderUsage'])->whereNumber('id');

    //Get User Credits
    Route::get('/user/credits', [CreditsController::class, 'getUserCredits']);

    /*
     | Get User Profile (locale-aware).
     |
     | `user_types` is loaded explicitly because this is the ONLY place the storefront
     | learns which price tier the signed-in user is on. The product page resolves the
     | tier price client-side from the variation's `price_variations` array, so with the
     | relation missing it matched nothing and every user saw the default price. It used
     | to arrive via `public $with = ['user_types.priceVariations']` on the auth model,
     | which was removed because it ran on EVERY authenticated request (App\Models\User:68).
     |
     | Load `user_types` only — NOT `user_types.priceVariations`. That second level is
     | what dragged the whole price table for every product into this response.
     */
    // Optional two-factor, managed by the customer. Re-confirmation rules live in the controller.
    Route::get('/user/two-factor', [\App\Http\Controllers\TwoFactorSettingsController::class, 'show']);
    Route::post('/user/two-factor/setup', [\App\Http\Controllers\TwoFactorSettingsController::class, 'setup'])->middleware('throttle:write');
    Route::post('/user/two-factor/confirm', [\App\Http\Controllers\TwoFactorSettingsController::class, 'confirm'])->middleware('throttle:write');
    Route::post('/user/two-factor/recovery-codes', [\App\Http\Controllers\TwoFactorSettingsController::class, 'regenerate'])->middleware('throttle:write');
    Route::delete('/user/two-factor/devices', [\App\Http\Controllers\TwoFactorSettingsController::class, 'forgetDevices'])->middleware('throttle:write');
    Route::delete('/user/two-factor', [\App\Http\Controllers\TwoFactorSettingsController::class, 'disable'])->middleware('throttle:write');

    Route::get('/user/profile', function (Request $request) {
        $user = $request->user()->loadMissing('user_types')->loadRecentActivity();

        return response()->json([
            'two_factor_enabled' => app(\App\Services\TwoFactor\StorefrontTwoFactor::class)->isEnabled($user),
            'user' => $user,
            'orders' => $user->orders,
            'credits' => $user->credits,
            'credits_balance' => $user->credits_balance,
            'total_purchases' => $user->total_purchases,
            'received_amount' => $user->received_amount,
        ]);
    });

    // Get credit notifications for the authenticated user
    Route::get('/user/notifications/credits', [NotificationController::class, 'getCreditNotifications']);

    //Get all user notifications
    Route::get('/user/notifications', [NotificationController::class, 'getAllNotifications']);

    // Polling endpoint (doesn't mark as read)
    Route::get('/user/notifications/poll', [NotificationController::class, 'getNotificationsForPolling']);

    // Logout (locale-aware)
    Route::post('/logout', [SessionController::class, 'destroy']);

    //update user profile
    Route::put('/user/update', [SessionController::class, 'updateProfile']);

    //Change User Password
    Route::put('/change-password', [SessionController::class, 'changePassword'])->middleware('throttle:auth');
});


//Global api Routes
Route::middleware('locale')->prefix('{locale}')->group(function () {

    //Get Dashboard Settings
    Route::get('/dashboard-settings', [DashboardController::class, 'index']);

    //General Route
    Route::get('/general', [GeneralController::class, 'index']);

    //Homepage Route
    Route::get('/home', [HomepageController::class, 'index'])->middleware('catalog.audience');

    //Category Route
    Route::get('/categories', [CategoryController::class, 'index']);

    //Subcategory Route
    Route::get('/categories/{slug}', [SubcategoryController::class, 'index'])->middleware('catalog.audience');

    //Products Route
    Route::get('/categories/{category_slug}/{subcategory_slug}', [ProductController::class, 'index'])->middleware('catalog.audience');

    //Single Product Route
    Route::get('/categories/{category_slug}/{subcategory_slug}/{slug}', [ProductController::class, 'SingleProduct'])->middleware('catalog.audience');

    //About Page Route
    Route::get('/about', [AboutController::class, 'index']);

    //Contact Page Route
    Route::get('/contact', [ContactController::class, 'index']);

    //Search Route
    Route::get('/search', [SearchController::class, 'index'])->middleware('catalog.audience');

    //Get Credits
    Route::get('/credit-types', [CreditsController::class, 'getCredits']);

    //Get single Credit Type
    Route::get('/credit-types/{slug}', [CreditsController::class, 'getSingleCreditType']);

    //Password Reset Routes
    Route::post('/forgot-password', [RegisteredUserController::class, 'forgotPasswordSendEmail'])
        ->middleware('throttle:auth-mail');
    Route::post('/reset-password', [RegisteredUserController::class, 'resetPasswordSendEmail'])
        ->middleware('throttle:auth');
});
