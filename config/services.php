<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URL'),
    ],

    /*
    | Yassen-Card supplier integration. The API token is a secret and must only
    | live in .env (never committed). `enabled` is a master switch so the sync
    | commands and order auto-fulfillment are no-ops until a token is configured.
    */
    'yassen' => [
        'base_url' => env('YASSEN_BASE_URL', 'https://api.yassen-card.com'),
        'token'    => env('YASSEN_API_TOKEN'),
        'enabled'  => env('YASSEN_SYNC_ENABLED', false),
        // Multiplier applied to the supplier's amount/quantity when calling
        // newOrder. Leave at 1 unless the live API expects a different unit.
        'qty_multiplier' => env('YASSEN_QTY_MULTIPLIER', 1),
        // Shape of a phone number sent as `playerId` for phone products: national8 (03123456),
        // strip_leading_zero, intl961 or e164. Unconfirmed with the supplier.
        'phone_format' => env('YASSEN_PHONE_FORMAT', 'national8'),
    ],

    /*
    | Allo Sharejle — the same platform as Yassen-Card (AlloSharejleConnector
    | extends YassenConnector). Token is a secret, .env only. No-op until
    | ALLOSHAREJLE_SYNC_ENABLED=true with a token set.
    */
    /*
    | Top Up (topupapp.net) B2B API v2. Bearer token; every call asks for USD. The server's
    | egress IP must be whitelisted by Top Up (a 403 means it is not, and is never a refund).
    */
    'topupapp' => [
        'base_url' => env('TOPUPAPP_BASE_URL', 'https://topupapp.net/api/v2/b2b'),
        'token'    => env('TOPUPAPP_API_TOKEN'),
        'enabled'  => env('TOPUPAPP_SYNC_ENABLED', false),
        'region_id' => env('TOPUPAPP_REGION_ID'),
        'search'   => env('TOPUPAPP_CATALOG_SEARCH'),
        'timeout_get' => env('TOPUPAPP_TIMEOUT_GET', 30),
        'timeout_preview' => env('TOPUPAPP_TIMEOUT_PREVIEW', 20),
        // Under the fulfil job's 85 s together with the preview.
        'timeout_post' => env('TOPUPAPP_TIMEOUT_POST', 60),
        // An order is refused (not sent) when the live price is this % above the stored cost.
        'price_tolerance_pct' => env('TOPUPAPP_PRICE_TOLERANCE_PCT', 2),
        'low_balance_usd' => env('TOPUPAPP_LOW_BALANCE_USD', 50),
        // Off until the shape of a delivered code is confirmed with Top Up.
        'vouchers_enabled' => env('TOPUPAPP_VOUCHERS_ENABLED', false),
        'phone_format' => env('TOPUPAPP_PHONE_FORMAT', 'national8'),
        'max_catalog_pages' => env('TOPUPAPP_MAX_CATALOG_PAGES', 50),
        'group_categories_by_default' => false,
    ],

    'allosharejle' => [
        'base_url' => env('ALLOSHAREJLE_BASE_URL', 'https://api.allosharejle.com'),
        'token'    => env('ALLOSHAREJLE_API_TOKEN'),
        'enabled'  => env('ALLOSHAREJLE_SYNC_ENABLED', false),
        'qty_multiplier' => env('ALLOSHAREJLE_QTY_MULTIPLIER', 1),
        'phone_format' => env('ALLOSHAREJLE_PHONE_FORMAT', 'national8'),
    ],

    /*
    | SwiftServices supplier integration (Perfect Panel v2). Auth is the `key`
    | query parameter — a secret that must only live in .env (never committed).
    | `enabled` is a master switch so the sync commands and order
    | auto-fulfillment are no-ops until a key is configured.
    */
    'swift' => [
        'base_url' => env('SWIFT_BASE_URL', 'https://swiftservices.store'),
        'key'      => env('SWIFT_API_KEY'),
        'enabled'  => env('SWIFT_SYNC_ENABLED', false),
    ],

    /*
    | 1xpanel supplier integration (Perfect Panel v2, like Swift). Auth is the
    | `key` query parameter — a secret that must only live in .env (never
    | committed). `enabled` is a master switch so the sync commands and order
    | auto-fulfillment are no-ops until a key is configured. The env prefix is
    | ONEXPANEL_ (not 1XPANEL_) because env-var names starting with a digit can't
    | be exported by POSIX shells / Docker / Forge.
    */
    '1xpanel' => [
        'base_url' => env('ONEXPANEL_BASE_URL', 'https://1xpanel.com'),
        'key'      => env('ONEXPANEL_API_KEY'),
        'enabled'  => env('ONEXPANEL_SYNC_ENABLED', false),
        // Read Quality/Speed/Refill/Link/Start time + Average time from the
        // panel's public /services page (the API has none of them). Cached 6 h.
        'scrape_details' => env('ONEXPANEL_SCRAPE_DETAILS', true),
        // New 1xpanel categories import as ONE product whose services are the
        // dropdown entries, like 1xpanel's own Category → Service order form.
        'group_categories_by_default' => true,
    ],

    /*
    | usharez supplier integration (https://bechaalanyconnect.usharez.com). Auth is
    | an `Authorization: Bearer <token>` header — a secret that must only live in
    | .env (never committed). Two independent product families sit behind one
    | account, each with its own switch so one can roll out without the other:
    |   quota  GET /api/quota/admin/stock  →  POST /api/v2/quota/admin/allocate (async, 202 + jobId)
    |                                         GET  /api/v2/quota/admin/status/{jobId} (polled)
    |   gift   GET /api/alfa-gifts         →  POST /api/alfa-gifts/purchase (synchronous)
    */
    'usharez' => [
        'base_url' => env('USHAREZ_BASE_URL', 'https://bechaalanyconnect.usharez.com'),
        'token'    => env('USHAREZ_API_KEY'),
        'enabled'  => env('USHAREZ_SYNC_ENABLED', false),

        // Quota stock prices arrive in LBP (660000 ≈ $7.4) but the storefront is
        // USD-only, so the connector divides by this. Fixed Settings
        // (usharez_lbp_per_usd) overrides it when set, so admins can update the
        // rate from the CMS without a deploy. A wrong value mis-prices the whole
        // catalog — review derived costs before enabling a category's import.
        'lbp_per_usd' => env('USHAREZ_LBP_PER_USD', 89500),

        'quota_enabled' => env('USHAREZ_QUOTA_ENABLED', true),
        // v2 async allocate (202 + jobId, polled by usharez:check-orders). Set
        // false to fall back to the v1 synchronous POST /api/quota/admin/allocate
        // without a deploy — v1 could time out while Alfa was slow.
        'quota_async' => env('USHAREZ_QUOTA_ASYNC', true),
        // The live token currently gets HTTP 403 on /api/alfa-gifts. The sync
        // tolerates that (logs a warning, keeps quota intact), so this stays on:
        // gifts start importing the moment usharez grants the permission.
        'gifts_enabled'  => env('USHAREZ_GIFTS_ENABLED', true),
        // Unverified along with the rest of the gifts payload — flip to 'lbp' if a
        // real response turns out to price gifts in lira.
        'gifts_currency' => env('USHAREZ_GIFTS_CURRENCY', 'usd'),
        'gift_max_qty'   => env('USHAREZ_GIFT_MAX_QTY', 10),

        // 'national8' keeps the operator's leading zero (03123456);
        // 'strip_leading_zero' sends 3123456. Confirm with the first live order.
        'phone_format' => env('USHAREZ_PHONE_FORMAT', 'national8'),
    ],

    /*
    | Optional two-factor for storefront customers (task 13). The CMS has its own settings.
    */
    'two_factor' => [
        'issuer' => env('TWO_FACTOR_ISSUER', 'Bechaalany Connect'),
        'remember_days' => (int) env('TWO_FACTOR_REMEMBER_DAYS', 30),
        'challenge_ttl' => 600,
        'challenge_attempts' => 5,
        // Seconds a code check waits for another check of the same challenge to finish.
        'challenge_lock_wait' => 5,
    ],

    /*
    | The second usharez account (Mobile Zone), linked to the primary one. Same API, its own
    | token. No default URL or token: it stays unconfigured until both are set. The LBP rate is
    | shared with the primary (fixed_settings.usharez_lbp_per_usd) unless USHAREZ_MZ_LBP_PER_USD.
    */
    'usharez-mz' => [
        'base_url' => env('USHAREZ_MZ_BASE_URL'),
        'token'    => env('USHAREZ_MZ_API_KEY'),
        'enabled'  => env('USHAREZ_MZ_SYNC_ENABLED', false),
        'lbp_per_usd' => env('USHAREZ_MZ_LBP_PER_USD', env('USHAREZ_LBP_PER_USD', 89500)),
        'quota_enabled' => env('USHAREZ_MZ_QUOTA_ENABLED', true),
        'quota_async' => env('USHAREZ_MZ_QUOTA_ASYNC', true),
        'gifts_enabled'  => env('USHAREZ_MZ_GIFTS_ENABLED', true),
        'gifts_currency' => env('USHAREZ_MZ_GIFTS_CURRENCY', 'usd'),
        'gift_max_qty'   => env('USHAREZ_MZ_GIFT_MAX_QTY', 10),
        'phone_format' => env('USHAREZ_MZ_PHONE_FORMAT', 'national8'),
        // Added to names and category names so "Internet Quota Bundles" is not listed twice.
        'name_suffix' => env('USHAREZ_MZ_NAME_SUFFIX', ' (Mobile Zone)'),
    ],

    /*
    | U-Manage supplier integration (https://api.umanageapp.uk/api/v1/external).
    | Auth is a PAIR of headers, X-API-Key + X-API-Secret — both secrets that must
    | only live in .env. Every endpoint is scoped by a store id: pin it with
    | UMANAGE_STORE_ID, otherwise the first store from GET /stores is used.
    | Five families across three order endpoints, grouped by the three switches
    | below (one HTTP call feeds both SMS families, and both telecom families).
    | Rate limit is 1000 requests/hour per key — see CheckUmanageOrders.
    */
    'umanage' => [
        'base_url' => env('UMANAGE_BASE_URL', 'https://api.umanageapp.uk/api/v1/external'),
        'key'      => env('UMANAGE_API_KEY'),
        'secret'   => env('UMANAGE_API_SECRET'),
        'store_id' => env('UMANAGE_STORE_ID'),
        'enabled'  => env('UMANAGE_SYNC_ENABLED', false),

        'bundles_enabled' => env('UMANAGE_BUNDLES_ENABLED', true),
        'sms_enabled'     => env('UMANAGE_SMS_ENABLED', true),
        'telecom_enabled' => env('UMANAGE_TELECOM_ENABLED', true),

        // Biggest "type any amount" Alfa / touch credit in USD; 0 = not offered. The store
        // sells up to $50, sending anything above $3 as several transfers.
        'sms_custom_max_usd' => (float) env('UMANAGE_SMS_CUSTOM_MAX_USD', 0),

        // Per-supplier LBP→USD override; normally left empty so the shared
        // platform rate below (or Fixed Settings) applies.
        'lbp_per_usd' => env('UMANAGE_LBP_PER_USD'),
    ],

    /*
    | Bycel / Power Group supplier integration (https://www.bycel.app/OutAPIV1/).
    |
    | Auth is ONE header, `InApiKey` — and, uniquely among our suppliers, the
    | calling server's egress IP must be WHITELISTED by Power Group. A bad key
    | answers "Unauthorized client"; a non-whitelisted IP answers "<ip> Forbidden".
    | Both are classified RETRYABLE, never as customer-facing failures: a host
    | migration that changes the egress IP would otherwise mass-refund and reject
    | every pending order. Test keys are prefixed TEST_.
    |
    | Bycel self-reports its FX rate PER CATALOG ROW (ValueOf1Dollar_LBP), so this
    | connector does NOT use the shared ExchangeRate helper and needs no LBP_PER_USD.
    |
    | buy_voucher returns no order id and no PIN — PINs appear ONLY in
    | /last_pin_report. See BycelPinResolver for the watermark + mutex + claim design.
    |
    | NOT importable, and why: alfa_sms_services has no prices and no purchase
    | endpoint; alfa_days_products is priced but has no purchase endpoint;
    | alfa_transfer_credits / touch_transfer_credits are purchasable but Power Group
    | publishes no cost for them (measure it as a /balance delta before enabling).
    */
    'bycel' => [
        'base_url' => env('BYCEL_BASE_URL', 'https://www.bycel.app/OutAPIV1/'),
        'key'      => env('BYCEL_API_KEY'),
        'enabled'  => env('BYCEL_SYNC_ENABLED', false),

        'vouchers_enabled' => env('BYCEL_VOUCHERS_ENABLED', true),
        'recharge_enabled' => env('BYCEL_RECHARGE_ENABLED', true),

        // The purchase mutex TTL is DERIVED from these timeouts in
        // BycelConnector::withPurchaseLock() — never configure it independently, or
        // a TTL below the worst-case request silently breaks the "one purchase in
        // flight" invariant the claim design depends on.
        'lock_wait_seconds' => env('BYCEL_LOCK_WAIT', 25),
        'timeout_get'       => env('BYCEL_TIMEOUT_GET', 30),
        'timeout_post'      => env('BYCEL_TIMEOUT_POST', 60),

        // In-lock poll while a freshly-bought PIN materialises. GETs only, but the
        // lock serialises every Bycel purchase while held — keep it short.
        'claim_attempts'   => env('BYCEL_CLAIM_ATTEMPTS', 3),
        'claim_backoff_ms' => env('BYCEL_CLAIM_BACKOFF_MS', 1000),

        // /last_pin_report page sizes, escalated until the page provably reaches
        // back past our watermark. Claiming without proven coverage is forbidden.
        'report_page_sizes' => [20, 50, 100, 200],

        'price_tolerance_lbp' => env('BYCEL_PRICE_TOLERANCE_LBP', 1.0),
        'face_tolerance_usd'  => env('BYCEL_FACE_TOLERANCE_USD', 0.005),

        // product_list says "Alfa Invoice"; last_pin_report says "alfa 4.5$ " (note
        // the trailing space). Two vocabularies — leave OFF until probing proves
        // they agree.
        // True only if nothing but this system buys on the Bycel account (no merchant app, no other
        // integration). Otherwise each voucher waits for staff on Supplier health. The product
        // name setting below filters candidates; it does not stand in for this.
        'account_api_only' => env('BYCEL_ACCOUNT_API_ONLY', false),
        'match_product_name' => env('BYCEL_MATCH_PRODUCT_NAME', false),

        'product_list_ttl' => env('BYCEL_PRODUCT_LIST_TTL', 600),

        // Emergency override for a wrong self-reported rate. null = trust the feed.
        'rate_override' => env('BYCEL_RATE_OVERRIDE'),
    ],

    /*
    | Shared platform LBP→USD divisor, used by every supplier that quotes in
    | Lebanese Pounds (usharez, umanage). Fixed Settings `lbp_per_usd` overrides
    | it so admins can update the rate from the CMS without a deploy; a
    | supplier-specific Fixed Settings column (e.g. usharez_lbp_per_usd) still
    | wins over both. See App\Services\Suppliers\ExchangeRate.
    */
    'lbp_per_usd' => env('LBP_PER_USD', 89500),

    /*
    | Shared secret for the HTTP cron entrypoints (CronController). When set, the
    | /api/cron/* routes require a matching `?token=` so only the host's cron can
    | trigger them. Leave empty to keep the endpoints open (like the host's other
    | tokenless wget jobs).
    */
    'auth' => [
        // Seconds a sign-up code check waits for another check of the same address.
        'verify_lock_wait' => env('AUTH_VERIFY_LOCK_WAIT', 5),
        // Pre-login mail (sign-up, recovery) across all addresses, per hour.
        'mail_hourly_cap' => env('AUTH_MAIL_HOURLY_CAP', 2000),
    ],

    // Supplier health lists an order still pending at its supplier after this many hours.
    'supplier_health' => [
        'stuck_after_hours' => (int) env('SUPPLIER_STUCK_AFTER_HOURS', 48),
    ],

    'cron' => [
        'header_only' => env('CRON_TOKEN_HEADER_ONLY', false),
        'token' => env('CRON_TOKEN'),
    ],

    /*
    | Shared with the Next.js server (same variable, server-side only). Lets NextAuth tell
    | the rate limiters the real client IP on the logins it makes on a customer's behalf.
    | See App\Support\ClientIp.
    */
    'internal_proxy' => [
        'secret' => env('INTERNAL_PROXY_SECRET'),
    ],

];
