<?php

namespace App\Http\Controllers\Cms;

use Hellotreedigital\Cms\Controllers\AdminRolesController as VendorAdminRolesController;
use Hellotreedigital\Cms\Models\Admin;

/**
 * Deleting a role used to delete every admin in it, and with them the log of what they did,
 * with no warning. A role that still has admins is refused; the whole list is, so a bulk
 * delete never does half of what was asked.
 */
class AdminRolesController extends VendorAdminRolesController
{
    public function destroy($id)
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $id)));
        $inUse = Admin::whereIn('admin_role_id', $ids)->count();

        if ($inUse > 0) {
            return redirect(config('hellotree.cms_route_prefix') . '/admin-roles')->with(
                'error',
                $inUse . ' admin(s) still have ' . (count($ids) > 1 ? 'one of these roles' : 'this role')
                    . '. Give them another role or delete them first. Nothing was deleted.'
            );
        }

        return parent::destroy($id);
    }
}
