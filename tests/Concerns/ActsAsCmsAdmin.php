<?php

namespace Tests\Concerns;

use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;

/** A super admin, or an admin whose role has the given rights on the given pages. */
trait ActsAsCmsAdmin
{
    /** @param array<string, string[]>|null $rights ['orders' => ['browse', 'read']], null for a super admin */
    protected function cmsAdmin(?array $rights = null): Admin
    {
        $roleId = null;
        if ($rights !== null) {
            $role = new AdminRole();
            $role->title = 'Role ' . uniqid();
            $role->save();
            $roleId = $role->id;

            foreach ($rights as $route => $granted) {
                $permission = new AdminRolePermission();
                $permission->admin_role_id = $roleId;
                $permission->cms_page_id = CmsPage::where('route', $route)->firstOrFail()->id;
                foreach (['browse', 'read', 'edit', 'add', 'delete'] as $right) {
                    $permission->{$right} = in_array($right, $granted, true) ? 1 : 0;
                }
                $permission->save();
            }
        }

        $admin = new Admin();
        $admin->forceFill([
            'name' => 'Staff', 'email' => 'staff_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'admin_role_id' => $roleId,
        ])->save();

        return $admin->refresh();
    }

    protected function cmsUrl(string $path): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/' . $path;
    }
}
