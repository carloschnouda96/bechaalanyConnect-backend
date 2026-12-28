<?php

namespace App\Http\Controllers\Cms;

use Hellotreedigital\Cms\Controllers\AdminsController as VendorAdminsController;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Http\Request;
use App\Support\AdminHierarchy;
use App\Support\CmsEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Keeps super admins out of reach of role admins.
 *
 * The vendor hides them from the list (whereNotNull('admin_role_id')) and nowhere else, so a role
 * with rights on the Admins page could open, overwrite or delete one by id. Saving one also forces
 * a role onto it, which demoted it on the spot.
 */
class AdminsController extends VendorAdminsController
{
    public function show($id)
    {
        $this->refuseIfSuperAdmin($id);

        return parent::show($id);
    }

    public function edit($id)
    {
        $this->refuseIfSuperAdmin($id);

        return parent::edit($id);
    }

    public function store(Request $request)
    {
        $request->validate([
            'email' => CmsEmail::rules($request->input('email')),
            'password' => ['required', 'confirmed', AdminHierarchy::passwordRule()],
        ]);

        return parent::store($request);
    }

    public function update(Request $request, $id)
    {
        $this->refuseIfSuperAdmin($id);
        // The vendor checks only that the two fields match, so "a" was a valid staff password.
        $request->validate([
            'email' => CmsEmail::rules($request->input('email'), Admin::whereKey($id)->value('email')),
            'password' => ['nullable', 'confirmed', AdminHierarchy::passwordRule()],
        ]);

        return parent::update($request, $id);
    }

    public function destroy($id)
    {
        $this->refuseIfSuperAdmin($id);

        // cms_logs has no foreign key to admins any more (2026_12_24_000002): what a former
        // member of staff did stays, with the address they had, after the account is gone.
        foreach (Admin::whereIn('id', array_filter(explode(',', (string) $id), 'ctype_digit'))->get() as $leaving) {
            DB::table('cms_logs')->where('admin_id', $leaving->id)->update(['admin_email' => $leaving->email]);
        }

        $response = parent::destroy($id);
        // Their second factor goes with them (no foreign key: the event trail stays).
        foreach (array_filter(explode(',', (string) $id), 'ctype_digit') as $deleted) {
            if (! Admin::whereKey((int) $deleted)->exists()) {
                app(\App\Services\Cms\AdminTwoFactorService::class)->disable((int) $deleted);
            }
        }

        return $response;
    }

    /** $id can be a comma-separated list: the vendor's bulk delete uses the same route. */
    private function refuseIfSuperAdmin($id): void
    {
        if (Auth::guard('admin')->user()->admin_role_id === null) {
            return;
        }

        if (Admin::whereIn('id', explode(',', (string) $id))->whereNull('admin_role_id')->exists()) {
            abort(403, 'Only a super admin can change a super admin.');
        }
    }
}
