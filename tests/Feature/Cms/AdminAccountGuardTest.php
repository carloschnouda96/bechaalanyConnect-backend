<?php

namespace Tests\Feature\Cms;

use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regressions from the 2026-11 security audit (run-2).
 *
 * 1. AdminMiddleware treats every verb but POST/PUT/DELETE as a read, and the vendor's
 *    Route::resource registers PATCH on admins, admin-roles and languages. So a role with
 *    only `read` on Admins could reset any admin's password, unlogged.
 * 2. AdminsController hides super admins from its list but its record actions take any id.
 */
class AdminAccountGuardTest extends TestCase
{
    private function role(array $routes, array $rights): AdminRole
    {
        $role = new AdminRole();
        $role->title = 'Staff ' . uniqid();
        $role->save();

        foreach (CmsPage::whereIn('route', $routes)->get() as $page) {
            $permission = new AdminRolePermission();
            $permission->admin_role_id = $role->id;
            $permission->cms_page_id = $page->id;
            foreach (['browse', 'read', 'edit', 'add', 'delete'] as $right) {
                $permission->{$right} = in_array($right, $rights, true) ? 1 : 0;
            }
            $permission->save();
        }

        return $role;
    }

    private function admin(?int $roleId): Admin
    {
        $admin = new Admin();
        $admin->name = 'Admin';
        $admin->email = 'admin_' . uniqid() . '@example.test';
        $admin->password = bcrypt('Original-Password1');
        $admin->admin_role_id = $roleId;
        $admin->save();

        return $admin->refresh();
    }

    private function payload(Admin $target, int $roleId): array
    {
        return [
            'name' => 'Changed',
            'email' => $target->email,
            'password' => 'Hijacked-Password1',
            'password_confirmation' => 'Hijacked-Password1',
            'admin_role_id' => $roleId,
        ];
    }

    private function assertPasswordUnchanged(Admin $admin): void
    {
        $this->assertTrue(Hash::check('Original-Password1', $admin->refresh()->password));
    }

    public function test_patch_on_an_admin_is_refused_for_a_read_only_role(): void
    {
        $role = $this->role(['admins'], ['browse', 'read']);
        $target = $this->admin($role->id);

        $this->actingAs($this->admin($role->id), 'admin')
            ->patch('/admin/admins/' . $target->id, $this->payload($target, $role->id))
            ->assertForbidden();

        $this->assertPasswordUnchanged($target);
    }

    public function test_method_override_cannot_reach_the_patch_route_either(): void
    {
        $role = $this->role(['admins'], ['browse', 'read']);
        $target = $this->admin($role->id);

        $this->actingAs($this->admin($role->id), 'admin')
            ->post('/admin/admins/' . $target->id, $this->payload($target, $role->id) + ['_method' => 'PATCH'])
            ->assertForbidden();

        $this->assertPasswordUnchanged($target);
    }

    public function test_patch_on_a_role_cannot_grant_new_rights(): void
    {
        $role = $this->role(['admin-roles', 'admins'], ['browse', 'read']);
        $page = CmsPage::where('route', 'admins')->firstOrFail();

        $this->actingAs($this->admin($role->id), 'admin')
            ->patch('/admin/admin-roles/' . $role->id, ['title' => 'x', 'edit_' . $page->id => 1])
            ->assertForbidden();

        $permission = AdminRolePermission::where('admin_role_id', $role->id)->where('cms_page_id', $page->id)->firstOrFail();
        $this->assertEquals(0, $permission->edit);
    }

    public function test_patch_on_a_language_is_refused(): void
    {
        $role = $this->role(['languages'], ['browse', 'read']);

        $this->actingAs($this->admin($role->id), 'admin')
            ->patch('/admin/languages/1', ['slug' => 'xx', 'title' => 't', 'direction' => 'ltr'])
            ->assertForbidden();
    }

    public function test_a_role_with_edit_cannot_change_a_super_admin(): void
    {
        $role = $this->role(['admins'], ['browse', 'read', 'edit']);
        $super = $this->admin(null);

        $this->actingAs($this->admin($role->id), 'admin')
            ->put('/admin/admins/' . $super->id, $this->payload($super, $role->id))
            ->assertForbidden();

        $this->assertPasswordUnchanged($super);
        $this->assertNull($super->refresh()->admin_role_id);
    }

    public function test_a_role_with_delete_cannot_remove_a_super_admin_even_in_a_mixed_list(): void
    {
        $role = $this->role(['admins'], ['browse', 'read', 'delete']);
        $super = $this->admin(null);
        $other = $this->admin($role->id);

        $this->actingAs($this->admin($role->id), 'admin')
            ->delete('/admin/admins/' . $other->id . ',' . $super->id)
            ->assertForbidden();

        $this->assertNotNull(Admin::find($super->id));
        $this->assertNotNull(Admin::find($other->id));
    }

    public function test_a_role_cannot_open_a_super_admin_record(): void
    {
        $role = $this->role(['admins'], ['browse', 'read', 'edit']);
        $super = $this->admin(null);
        $acting = $this->actingAs($this->admin($role->id), 'admin');

        $acting->get('/admin/admins/' . $super->id)->assertForbidden();
        $acting->get('/admin/admins/' . $super->id . '/edit')->assertForbidden();
    }

    public function test_a_role_with_edit_can_still_change_another_role_admin(): void
    {
        $role = $this->role(['admins'], ['browse', 'read', 'edit']);
        $target = $this->admin($role->id);

        $this->actingAs($this->admin($role->id), 'admin')
            ->put('/admin/admins/' . $target->id, $this->payload($target, $role->id))
            ->assertOk();

        $this->assertTrue(Hash::check('Hijacked-Password1', $target->refresh()->password));
    }

    public function test_a_super_admin_can_still_change_and_delete_any_admin(): void
    {
        $role = $this->role(['admins'], ['browse']);
        $target = $this->admin($role->id);
        $otherSuper = $this->admin(null);
        $acting = $this->actingAs($this->admin(null), 'admin');

        $acting->put('/admin/admins/' . $target->id, $this->payload($target, $role->id))->assertOk();
        $acting->delete('/admin/admins/' . $otherSuper->id)->assertRedirect();

        $this->assertNull(Admin::find($otherSuper->id));
    }

    /*
     | QA 2026-12 (ACC-005, ACC-006, ACC-007): a right on Admins or Admin roles was the same as
     | every right, deleting staff erased what they did, and an admin's own password needed
     | neither the current one nor any strength.
     */

    public function test_a_role_admin_cannot_change_any_role(): void
    {
        $role = $this->role(['admin-roles'], ['browse', 'read', 'edit', 'add', 'delete']);
        $users = CmsPage::where('route', 'users')->value('id');
        $acting = $this->actingAs($this->admin($role->id), 'admin');

        $acting->put('/admin/admin-roles/' . $role->id, ['title' => $role->title, "browse_$users" => 1, "edit_$users" => 1])->assertForbidden();
        $acting->post('/admin/admin-roles', ['title' => 'Made by staff', "browse_$users" => 1])->assertForbidden();
        $acting->delete('/admin/admin-roles/' . $role->id)->assertForbidden();

        $this->assertFalse(AdminRolePermission::where(['admin_role_id' => $role->id, 'cms_page_id' => $users])->exists());
        $this->assertNotNull(AdminRole::find($role->id));
    }

    public function test_a_role_admin_cannot_change_their_own_role(): void
    {
        $mine = $this->role(['admins'], ['browse', 'read', 'edit']);
        $other = $this->role(['admins'], ['browse']);
        $me = $this->admin($mine->id);

        $this->actingAs($me, 'admin')->put('/admin/admins/' . $me->id, $this->payload($me, $other->id))->assertForbidden();

        $this->assertSame($mine->id, (int) $me->refresh()->admin_role_id);
    }

    public function test_a_role_admin_cannot_touch_an_admin_who_holds_rights_they_lack(): void
    {
        $mine = $this->role(['admins'], ['browse', 'read', 'edit', 'delete']);
        $stronger = $this->role(['admins', 'users'], ['browse', 'read', 'edit', 'delete']);
        $target = $this->admin($stronger->id);
        $acting = $this->actingAs($this->admin($mine->id), 'admin');

        $acting->put('/admin/admins/' . $target->id, $this->payload($target, $stronger->id))->assertForbidden();
        $acting->delete('/admin/admins/' . $target->id)->assertForbidden();

        $this->assertPasswordUnchanged($target);
    }

    public function test_a_role_admin_cannot_hand_out_a_role_with_rights_they_lack(): void
    {
        $mine = $this->role(['admins'], ['browse', 'read', 'edit', 'add']);
        $stronger = $this->role(['admins', 'users'], ['browse', 'read', 'edit', 'add']);
        $colleague = $this->admin($mine->id);
        $acting = $this->actingAs($this->admin($mine->id), 'admin');
        $new = ['name' => 'New', 'password' => 'Brand-New-Password1', 'password_confirmation' => 'Brand-New-Password1'];

        $acting->put('/admin/admins/' . $colleague->id, $this->payload($colleague, $stronger->id))->assertForbidden();
        $acting->post('/admin/admins', $new + ['email' => 'strong_' . uniqid() . '@example.test', 'admin_role_id' => $stronger->id])->assertForbidden();
        $this->assertSame($mine->id, (int) $colleague->refresh()->admin_role_id);

        $email = 'same_' . uniqid() . '@example.test';
        $acting->post('/admin/admins', $new + ['email' => $email, 'admin_role_id' => $mine->id])->assertOk();
        $this->assertSame($mine->id, (int) Admin::where('email', $email)->value('admin_role_id'));
    }

    public function test_a_role_that_still_has_admins_cannot_be_deleted(): void
    {
        $inUse = $this->role(['orders'], ['browse']);
        $member = $this->admin($inUse->id);
        $empty = $this->role(['orders'], ['browse']);
        $acting = $this->actingAs($this->admin(null), 'admin');

        $acting->delete('/admin/admin-roles/' . $inUse->id . ',' . $empty->id)->assertRedirect()->assertSessionHas('error');
        $this->assertNotNull(AdminRole::find($inUse->id));
        $this->assertNotNull(AdminRole::find($empty->id), 'a refused list deletes nothing');
        $this->assertNotNull(Admin::find($member->id));

        $acting->delete('/admin/admin-roles/' . $empty->id)->assertRedirect();
        $this->assertNull(AdminRole::find($empty->id));
    }

    public function test_deleting_an_admin_keeps_what_they_did_with_their_address(): void
    {
        $gone = $this->admin($this->role(['orders'], ['browse'])->id);
        $page = CmsPage::where('route', 'orders')->value('id');
        \DB::table('cms_logs')->insert(['admin_id' => $gone->id, 'cms_page_id' => $page, 'record_id' => 77, 'action' => 'edited', 'created_at' => now(), 'updated_at' => now()]);
        $acting = $this->actingAs($this->admin(null), 'admin');

        $acting->delete('/admin/admins/' . $gone->id)->assertRedirect();

        $this->assertNull(Admin::find($gone->id));
        $this->assertSame($gone->email, \DB::table('cms_logs')->where('admin_id', $gone->id)->value('admin_email'));
        $acting->get('/admin/logs')->assertOk()->assertSee($gone->email);
    }

    public function test_an_admin_changes_their_own_password_only_with_the_current_one_and_a_real_one(): void
    {
        $me = $this->admin($this->role(['orders'], ['browse'])->id);
        $acting = $this->actingAs($me, 'admin');
        $new = 'A-Much-Better-Password2';

        $acting->post('/admin/profile/edit', ['name' => 'Me', 'password' => $new, 'password_confirmation' => $new])->assertSessionHasErrors('current_password');
        $acting->post('/admin/profile/edit', ['name' => 'Me', 'password' => $new, 'password_confirmation' => $new, 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $acting->post('/admin/profile/edit', ['name' => 'Me', 'password' => 'a', 'password_confirmation' => 'a', 'current_password' => 'Original-Password1'])->assertSessionHasErrors('password');
        $this->assertPasswordUnchanged($me);

        $acting->post('/admin/profile/edit', ['name' => 'Me', 'password' => $new, 'password_confirmation' => $new, 'current_password' => 'Original-Password1'])->assertOk();
        $this->assertTrue(Hash::check($new, $me->refresh()->password));
    }

    public function test_an_admin_can_still_change_their_name_without_any_password(): void
    {
        $me = $this->admin($this->role(['orders'], ['browse'])->id);

        $this->actingAs($me, 'admin')->post('/admin/profile/edit', ['name' => 'Renamed'])->assertOk();

        $this->assertSame('Renamed', $me->refresh()->name);
        $this->assertPasswordUnchanged($me);
    }

    public function test_a_super_admin_cannot_give_staff_a_one_letter_password(): void
    {
        $target = $this->admin($this->role(['orders'], ['browse'])->id);

        $this->actingAs($this->admin(null), 'admin')
            ->put('/admin/admins/' . $target->id, ['name' => 'T', 'email' => $target->email, 'admin_role_id' => $target->admin_role_id, 'password' => 'a', 'password_confirmation' => 'a'])
            ->assertSessionHasErrors('password');

        $this->assertPasswordUnchanged($target);
    }
}
