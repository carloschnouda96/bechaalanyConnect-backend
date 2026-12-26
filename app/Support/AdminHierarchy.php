<?php

namespace App\Support;

use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/**
 * What a role admin may do on the Admins and Admin roles pages.
 *
 * The vendor compares nothing, so a right on either page was the same as every right: a role
 * could add rights to itself, an admin could move themselves to a stronger role, and anyone
 * with `edit` on Admins could set the password of an admin who holds more. The rules:
 *
 *  - only a super admin writes Admin roles;
 *  - a role admin never changes their own role;
 *  - a role admin cannot edit or delete an admin whose role holds a right theirs lacks,
 *    and cannot hand out such a role.
 *
 * Called from CmsAdminMiddleware, so it holds whichever controller a route reaches.
 */
class AdminHierarchy
{
    private const RIGHTS = ['browse', 'read', 'edit', 'add', 'delete'];

    /** The password rule for every CMS account. Customers get 8; staff hold more. */
    public static function passwordRule(): Password
    {
        return Password::min(10)->letters()->numbers();
    }

    /** True when role $roleId holds no right that role $actorRoleId lacks. */
    public static function within(int $roleId, int $actorRoleId): bool
    {
        if ($roleId === $actorRoleId) {
            return true;
        }

        $mine = AdminRolePermission::where('admin_role_id', $actorRoleId)->get()->keyBy('cms_page_id');

        foreach (AdminRolePermission::where('admin_role_id', $roleId)->get() as $theirs) {
            foreach (self::RIGHTS as $right) {
                if ($theirs->{$right} && empty($mine[$theirs->cms_page_id]?->{$right})) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Why this role admin may not make this write, or null when they may.
     *
     * @param  string       $page    'admins' or 'admin-roles'
     * @param  string|null  $record  the id segment of the path (a comma list on bulk delete)
     */
    public static function refusal(int $actorId, int $actorRoleId, string $page, ?string $record, Request $request): ?string
    {
        if ($page === 'admin-roles') {
            return 'Only a super admin can add, change or delete roles.';
        }

        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $record))));

        foreach (Admin::whereIn('id', $ids)->get() as $target) {
            if ($target->admin_role_id === null || ! self::within((int) $target->admin_role_id, $actorRoleId)) {
                return 'This admin holds rights your role does not, so only a super admin can change them.';
            }
        }

        if ($request->isMethod('DELETE')) {
            return in_array($actorId, $ids, true) ? 'You cannot delete your own account.' : null;
        }

        // A create or an edit: the role being handed out.
        $role = $request->input('admin_role_id');
        if ($role === null || $role === '' || $role === []) {
            return null; // the form's own "required" answers this
        }
        if (! is_scalar($role) || ! ctype_digit((string) $role) || ! AdminRole::whereKey((int) $role)->exists()) {
            return 'Choose a role for this admin.';
        }
        if (in_array($actorId, $ids, true) && (int) $role !== $actorRoleId) {
            return 'Only a super admin can change your own role.';
        }
        if (! self::within((int) $role, $actorRoleId)) {
            return 'That role holds rights your own role does not, so only a super admin can assign it.';
        }

        return null;
    }
}
