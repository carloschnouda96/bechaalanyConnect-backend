<?php

/*
|--------------------------------------------------------------------------
| CMS generated routes for signed in admins
|--------------------------------------------------------------------------
*/

Route::prefix(config('hellotree.cms_route_prefix'))->middleware(['admin'])->group(function () {

    /* Start admin route group */

    /*
     | Overrides the vendor's page-schema editor so App\Services\Cms\SchemaGuard runs
     | after every save. editDatabase() re-asserts column types from an argument-less
     | Blueprint call and forces every column NULLable, which silently narrows
     | decimal(20,8) supplier costs to decimal(8,2) and drops NOT NULL.
     |
     | Same method+URI as the vendor route; the later registration replaces it.
     */
    Route::put('/cms-pages/{id}', 'App\Http\Controllers\Cms\CmsPagesController@update');
    Route::post('/cms-pages', 'App\Http\Controllers\Cms\CmsPagesController@store');

    /*
     | Bulk approve / reject.
     |
     | MUST be registered before the `{id}` routes below: Laravel matches in
     | registration order, so `{id}` would otherwise swallow `bulk-status` and the
     | request would arrive at update() with $id = 'bulk-status'. This is the same
     | class of bug that made DELETE /user/notifications/delete-read unreachable.
     |
     | PUT, not POST: AdminMiddleware maps POST to the `add` permission and PUT to
     | `edit`, so POST would demand create rights to change a status.
     */
    /*
     | KYC review queue. A custom page (cms_pages.custom_page = 1), so the vendor's
     | generic CRUD routes are not generated for it.
     |
     | The `document` route is what makes KYC reviewable at all now that the ID photos
     | and selfies live on the private disk — the vendor's image field calls
     | Storage::url() on the default disk and cannot reach them.
     */
    Route::get('/kyc-queue', 'App\Http\Controllers\Cms\KycController@index');
    Route::get('/kyc-queue/{id}', 'App\Http\Controllers\Cms\KycController@show')->whereNumber('id');
    Route::get('/kyc-queue/{id}/document/{slot}', 'App\Http\Controllers\Cms\KycController@document')->whereNumber('id');
    Route::put('/kyc-queue/{id}', 'App\Http\Controllers\Cms\KycController@update')->whereNumber('id');

    // The vendor Supplier imports list plus a Source filter. Same URI as the generated
    // vendor route, which this replaces; the page stays custom_page = 0.
    Route::get('/supplier-categories', 'App\Http\Controllers\Cms\SupplierImportsController@index');

    // The vendor list with a search that also finds an order by number or customer and a product by name.
    foreach (\App\Http\Controllers\Cms\ListSearchController::PAGES as $searchedPage) {
        Route::get('/' . $searchedPage, 'App\Http\Controllers\Cms\ListSearchController@index')->defaults('route', $searchedPage);
    }

    // The Order page of every list, as one field (PHP drops inputs after the 1000th).
    Route::put('/{page}/order/positions', 'App\Http\Controllers\Cms\ListOrderController@update');

    // Vendor saves with the checks a page schema cannot express: taken slugs, email addresses, rates.
    foreach (['categories', 'subcategories', 'user-types', 'credits-types', 'seo-pages', 'contact-details', 'product-price-variations', 'fixed-settings', 'homepage-settings', 'banner-swiper'] as $checkedPage) {
        Route::post('/' . $checkedPage, 'App\Http\Controllers\Cms\CheckedPageController@store')->defaults('route', $checkedPage);
        Route::put('/' . $checkedPage . '/{id}', 'App\Http\Controllers\Cms\CheckedPageController@update')->whereNumber('id')->defaults('route', $checkedPage);
    }

    // Supplier balances, plus a retry for orders that were charged and approved but
    // never reached the supplier. PUT so AdminMiddleware maps it to `edit` rights.
    Route::get('/supplier-health', 'App\Http\Controllers\Cms\SupplierHealthController@index');
    Route::put('/supplier-health/retry/{id}', 'App\Http\Controllers\Cms\SupplierHealthController@retry')->whereNumber('id');
    Route::put('/supplier-health/orders/{id}/mark-delivered', 'App\Http\Controllers\Cms\SupplierHealthController@markDelivered')->whereNumber('id');
    // "Sync now": run one supplier's catalog sync immediately instead of waiting for the
    // hourly cron. {key} is checked against SupplierRegistry::enabled() in the controller.
    Route::put('/supplier-health/sync/{key}', 'App\Http\Controllers\Cms\SupplierHealthController@sync')
        ->where('key', '[a-z0-9_-]+');
    // Bycel gives no order id on purchase, so an admin sometimes has to pick which
    // report row belongs to an order. PUT (not POST): AdminMiddleware maps POST to
    // the `add` permission and PUT to `edit`.
    Route::put('/supplier-health/bycel/{purchase}/claim/{merchantPurchaseId}', 'App\Http\Controllers\Cms\SupplierHealthController@claimBycelPin')
        ->whereNumber('purchase')->whereNumber('merchantPurchaseId');
    Route::put('/supplier-health/bycel/{purchase}/abandon', 'App\Http\Controllers\Cms\SupplierHealthController@abandonBycelPurchase')
        ->whereNumber('purchase');

    Route::put('/orders/bulk-status', 'App\Http\Controllers\Cms\OrdersController@bulkStatus');
    Route::put('/credits-transfer/bulk-status', 'App\Http\Controllers\Cms\CreditsController@bulkStatus');

    /*
     | Records the CMS deleted but did not remove.
     |
     | orders, credits_transfer and users soft-delete (2026_08_10_000009), and the vendor
     | strips only the `cms_draft_flag` scope from its queries — never the SoftDeletingScope
     | — so a deleted row is invisible everywhere else while still holding every RESTRICT
     | foreign key pointed at it.
     |
     | PUT for restore and DELETE for purge, not POST: AdminMiddleware maps POST to the
     | `add` permission, PUT to `edit` and DELETE to `delete`.
     |
     | `{type}` is matched against a hardcoded whitelist in the controller; the `where`
     | here keeps a bad value from ever reaching it.
     */
    Route::get('/deleted-records', 'App\Http\Controllers\Cms\TrashController@index');
    Route::put('/deleted-records/{type}/{id}/restore', 'App\Http\Controllers\Cms\TrashController@restore')
        ->where('type', 'orders|credits-transfer|users')->whereNumber('id');
    Route::delete('/deleted-records/{type}/{id}', 'App\Http\Controllers\Cms\TrashController@purge')
        ->where('type', 'orders|credits-transfer|users')->whereNumber('id');

    /*
     | Guarded catalog deletes.
     |
     | Same method+URI as the vendor's generated delete routes, so the later registration
     | replaces them (routes/web.php documents the mechanism). `{id}` is deliberately NOT
     | whereNumber()'d: the vendor's bulk-delete JS posts a comma-separated list of ids.
     |
     | Without this, deleting a product or a variation that any order — including an
     | invisible soft-deleted one — points at fails with a raw SQLSTATE 1451.
     */
    Route::delete('/products/{id}', 'App\Http\Controllers\Cms\CatalogDeleteController@destroyProduct');
    Route::delete('/products-variations/{id}', 'App\Http\Controllers\Cms\CatalogDeleteController@destroyVariation');

    /*
     | The product page as the one place a product is set up (Cms\ProductEditorController):
     | the vendor edit page plus a Variations card with every price, a quick-add row, and
     | a create that lands on that page instead of the product list.
     |
     | GET edit / POST store replace the vendor's identical URIs. The two sub-resources
     | have three segments and a numeric {id}, so they cannot swallow the vendor's
     | literal `/products/edit/images`. POST .../variations maps to the Products `add`
     | right in AdminMiddleware, PUT .../prices to `edit`.
     */
    Route::get('/products/{id}/edit', 'App\Http\Controllers\Cms\ProductEditorController@edit')->whereNumber('id');
    Route::post('/products', 'App\Http\Controllers\Cms\ProductEditorController@store');
    Route::put('/products/{id}', 'App\Http\Controllers\Cms\ProductEditorController@update')->whereNumber('id');
    Route::post('/products/{id}/variations', 'App\Http\Controllers\Cms\ProductEditorController@addVariation')->whereNumber('id');
    Route::put('/products/{id}/prices', 'App\Http\Controllers\Cms\ProductEditorController@prices')->whereNumber('id');
    // Which user types may see this product and each of its variations (CatalogVisibility).
    Route::put('/products/{id}/visibility', 'App\Http\Controllers\Cms\ProductEditorController@visibility')->whereNumber('id');
    // "Add supplier plans": gather supplier variations into a product staff created
    // (VariationPlacementObserver locks each one there), and send one back.
    Route::get('/products/{id}/attachable-variations', 'App\Http\Controllers\Cms\ProductEditorController@attachableVariations')->whereNumber('id');
    Route::put('/products/{id}/variations/attach', 'App\Http\Controllers\Cms\ProductEditorController@attachVariations')->whereNumber('id');
    Route::put('/products/{id}/variations/{variation}/release', 'App\Http\Controllers\Cms\ProductEditorController@releaseVariation')->whereNumber(['id', 'variation']);

    // Variation form save: vendor save, then the form's one pricing choice applied
    // through VariationPricing (Cms\VariationFormController). whereNumber keeps the
    // vendor's literal `PUT /products-variations/edit/images` and `/order` reachable.
    Route::post('/products-variations', 'App\Http\Controllers\Cms\VariationFormController@store');
    Route::put('/products-variations/{id}', 'App\Http\Controllers\Cms\VariationFormController@update')->whereNumber('id');

    // Public + per-user-type price (fixed or profit % on cost) for every variation. Replaced the
    // former Bulk pricing page (catalog-pricing), whose actions are its bulk bar.
    // PUT so AdminMiddleware maps it to `edit`.
    Route::get('/price-matrix', 'App\Http\Controllers\Cms\PriceMatrixController@index');
    Route::put('/price-matrix', 'App\Http\Controllers\Cms\PriceMatrixController@update');

    /*
     | Bulk catalog editing: export to CSV, edit in a spreadsheet, upload, review, apply.
     |
     | POST (not PUT) for both write steps: AdminMiddleware maps POST to the `add`
     | permission, and an import can create products, so `add` is the honest right to
     | require. `/preview` is registered before the bare POST so the two do not overlap.
     */
    /*
     | Sales report (task 07). All GET and all literal, so no {id} wildcard can swallow them.
     | Browse opens the page; read produces an output (see CmsAdminMiddleware).
     */
    Route::get('/orders-report', 'App\Http\Controllers\Cms\OrdersReportController@index');
    Route::get('/orders-report/print', 'App\Http\Controllers\Cms\OrdersReportController@print');
    Route::get('/orders-report/pdf', 'App\Http\Controllers\Cms\OrdersReportController@pdf');
    Route::get('/orders-report/csv', 'App\Http\Controllers\Cms\OrdersReportController@csv');

    Route::get('/catalog-import', 'App\Http\Controllers\Cms\CatalogImportController@index');
    Route::get('/catalog-import/export', 'App\Http\Controllers\Cms\CatalogImportController@export');
    Route::post('/catalog-import/preview', 'App\Http\Controllers\Cms\CatalogImportController@preview');
    Route::post('/catalog-import', 'App\Http\Controllers\Cms\CatalogImportController@commit');

    /*
     | Streams a top-up receipt off the private disk.
     |
     | The same fix, for the same reason, as /kyc-queue/{id}/document/{slot} above: the
     | vendor's `image` field calls Storage::url() on the default (public) disk and
     | cannot reach a private file, so without this route every receipt in the CMS is a
     | broken image — on the only screen where a top-up is approved.
     |
     | Three segments, so it cannot collide with the vendor's GET /credits-transfer/{id}.
     */
    Route::get('/credits-transfer/{id}/receipt', 'App\Http\Controllers\Cms\CreditsController@receipt')
        ->whereNumber('id');

    Route::put('/orders/{id}', 'App\Http\Controllers\Cms\OrdersController@update')->whereNumber('id');
    Route::put('/credits-transfer/{id}', 'App\Http\Controllers\Cms\CreditsController@update')->whereNumber('id');
    Route::post('/users', 'App\Http\Controllers\Cms\UsersController@store');
    Route::put('/users/{id}', 'App\Http\Controllers\Cms\UsersController@update')->whereNumber('id');

    // An admin's own second factor (the `profile` segment needs no cms_pages row) and the super-admin page.
    Route::get('/profile/two-factor', 'App\Http\Controllers\Cms\AdminTwoFactorProfileController@show')->name('admin-2fa-profile');
    Route::put('/profile/two-factor/enrol', 'App\Http\Controllers\Cms\AdminTwoFactorProfileController@enrol');
    Route::put('/profile/two-factor/recovery-codes', 'App\Http\Controllers\Cms\AdminTwoFactorProfileController@regenerate');
    Route::get('/admin-security', 'App\Http\Controllers\Cms\AdminSecurityController@index');
    Route::put('/admin-security/{id}/reset-two-factor', 'App\Http\Controllers\Cms\AdminSecurityController@reset')->whereNumber('id');

    // A record tied to money must be rejected before it can be deleted.
    Route::delete('/orders/{id}', 'App\Http\Controllers\Cms\GuardedRecordDeleteController@destroyOrders');
    Route::delete('/credits-transfer/{id}', 'App\Http\Controllers\Cms\GuardedRecordDeleteController@destroyTransfers');
    Route::delete('/credits-types/{id}', 'App\Http\Controllers\Cms\CatalogDeleteController@destroyCreditsType');

    // The only way staff change a balance by hand: through the ledger, with a reason.
    Route::get('/users/{id}/balance', 'App\Http\Controllers\Cms\UserBalanceController@show')->whereNumber('id');
    Route::put('/users/{id}/balance', 'App\Http\Controllers\Cms\UserBalanceController@adjust')->whereNumber('id');
    // Staff reset of a customer's two-factor (lost phone and recovery codes).
    Route::get('/users/{id}/two-factor', 'App\Http\Controllers\Cms\UserTwoFactorController@show')->whereNumber('id');
    Route::put('/users/{id}/two-factor', 'App\Http\Controllers\Cms\UserTwoFactorController@reset')->whereNumber('id');

    /*
     | Vendor CRUD actions refused outright (registered after — and so over — the vendor's
     | identical URIs). cms_pages.add/delete alone only hide the buttons from role admins;
     | see LockedCmsActionController for why each one must never run.
     */
    $locked = 'App\Http\Controllers\Cms\LockedCmsActionController@refuse';
    Route::get('/orders/create', $locked)->defaults('page', 'orders');
    Route::post('/orders', $locked)->defaults('page', 'orders');
    Route::get('/credits-transfer/create', $locked)->defaults('page', 'credits-transfer');
    Route::post('/credits-transfer', $locked)->defaults('page', 'credits-transfer');
    foreach (['statuses', 'product-type', 'verification-statuses'] as $referencePage) {
        Route::get('/' . $referencePage . '/create', $locked)->defaults('page', $referencePage);
        Route::post('/' . $referencePage, $locked)->defaults('page', $referencePage);
        Route::delete('/' . $referencePage . '/{id}', $locked)->defaults('page', $referencePage);
    }

    /*
     | AdminMiddleware treats every verb but POST, PUT and DELETE as a read, so PATCH on these
     | vendor resources needed only `read` and wrote no CMS log. The forms submit PUT. These
     | replace the vendor routes only when the URI matches exactly, parameter name included.
     */
    Route::patch('/admins/{admin}', $locked)->defaults('page', 'admins');
    Route::patch('/admin-roles/{admin_role}', $locked)->defaults('page', 'admin-roles');
    Route::patch('/languages/{language}', $locked)->defaults('page', 'languages');

    /* The site is built for exactly `en` and `ar`: only the title and direction may change. */
    Route::get('/languages/create', $locked)->defaults('page', 'languages');
    Route::post('/languages', $locked)->defaults('page', 'languages');
    Route::delete('/languages/{language}', $locked)->defaults('page', 'languages');
    Route::match(['put', 'patch'], '/languages/{language}', 'App\Http\Controllers\Cms\LanguagesController@update');

    /* Super admins are hidden from the vendor list but its record actions take any id. */
    Route::get('/admins/{admin}', 'App\Http\Controllers\Cms\AdminsController@show');
    Route::get('/admins/{admin}/edit', 'App\Http\Controllers\Cms\AdminsController@edit');
    // PUT|PATCH like the vendor resource: a route cache keeps a vendor route whose verbs differ. PATCH is refused by the middleware.
    Route::match(['put', 'patch'], '/admins/{admin}', 'App\Http\Controllers\Cms\AdminsController@update');
    Route::delete('/admins/{admin}', 'App\Http\Controllers\Cms\AdminsController@destroy');
    Route::post('/admins', 'App\Http\Controllers\Cms\AdminsController@store');
    // A role that still has admins is not deleted: the foreign key used to take them with it.
    Route::post('/admin-roles', 'App\Http\Controllers\Cms\AdminRolesController@store');
    Route::match(['put', 'patch'], '/admin-roles/{admin_role}', 'App\Http\Controllers\Cms\AdminRolesController@update');
    Route::delete('/admin-roles/{admin_role}', 'App\Http\Controllers\Cms\AdminRolesController@destroy');
    // An admin's own password: the current one is asked for, and it has to be a real password.
    Route::post('/profile/edit', 'App\Http\Controllers\Cms\AdminProfileController@update');

    /* Media library: without the small copies made for the website, and deleting a picture deletes them too. */
    Route::get('/cms-media', 'App\Http\Controllers\Cms\MediaController@showMedia')->name('cms-media');
    Route::delete('/cms-media/destroy', 'App\Http\Controllers\Cms\MediaController@destroy');


	/* End admin route group */

});
