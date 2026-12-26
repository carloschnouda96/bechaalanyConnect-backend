<?php

namespace Tests\Feature\Cms;

use App\Category;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\TestCase;

/** The CMS log recorded role admins only: what a super admin changed left no trace. */
class StaffLogTest extends TestCase
{
    use ActsAsCmsAdmin;

    private function category(): Category
    {
        return Category::create(['slug' => 'log-' . uniqid(), 'is_active' => 1, 'image' => 'x.png']);
    }

    private function form(Category $category): array
    {
        return ['slug' => $category->slug, 'is_active' => 'on', 'draft_cms_field' => 0, 'secret_note' => 'p4ssw0rd-in-the-form',
            'en' => ['title' => 'T', 'description' => ''], 'ar' => ['title' => 'T', 'description' => '']];
    }

    public function test_every_change_is_logged_once_for_super_and_role_admins(): void
    {
        foreach ([null, ['categories' => ['browse', 'read', 'edit', 'add', 'delete']]] as $rights) {
            $admin = $this->cmsAdmin($rights);
            $category = $this->category();
            $this->actingAs($admin, 'admin');

            $this->get($this->cmsUrl('categories'))->assertOk();
            $this->putJson($this->cmsUrl('categories/' . $category->id), $this->form($category))->assertOk();
            $this->delete($this->cmsUrl('categories/' . $category->id))->assertRedirect();

            $rows = DB::table('cms_logs')->where('admin_id', $admin->id)->orderBy('id')->get();
            $this->assertSame([['edited', (string) $category->id], ['deleted', (string) $category->id]], $rows->map(fn ($row) => [$row->action, $row->record_id])->all());
            $this->assertStringNotContainsString('p4ssw0rd', json_encode($rows));
        }
    }

    /** Somebody whose save was refused did not edit the record. */
    public function test_a_refused_save_is_not_logged(): void
    {
        foreach ([null, ['users' => ['browse', 'read', 'edit', 'add'], 'fixed-settings' => ['browse', 'read', 'edit']]] as $rights) {
            $admin = $this->cmsAdmin($rights);
            $user = User::forceCreate(['username' => 'log_' . uniqid(), 'email' => uniqid('log') . '@example.test', 'password' => bcrypt('secret-Password1')]);
            $this->actingAs($admin, 'admin');

            $this->putJson($this->cmsUrl('users/' . $user->id), ['record_version' => 'from-an-old-form'])->assertStatus(422);
            $this->postJson($this->cmsUrl('users'), ['email' => 'not-an-email'])->assertStatus(422);
            $this->from($this->cmsUrl('users'))->put($this->cmsUrl('users/' . $user->id), ['record_version' => 'from-an-old-form'])->assertRedirect();

            $this->assertSame([], DB::table('cms_logs')->where('admin_id', $admin->id)->pluck('action')->all());
        }
    }

    public function test_a_super_admin_can_still_delete_a_long_selection(): void
    {
        $admin = $this->cmsAdmin();
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $ids[] = $this->category()->id;
        }
        $list = implode(',', array_merge($ids, range(90000001, 90000040)));

        foreach ([$admin, $this->cmsAdmin(['categories' => ['browse', 'delete']])] as $who) {
            $this->actingAs($who, 'admin')->delete($this->cmsUrl('categories/' . $list))->assertRedirect();
        }

        $this->assertSame(0, Category::whereIn('id', $ids)->count());
        $this->assertLessThanOrEqual(191, strlen(DB::table('cms_logs')->where('admin_id', $admin->id)->value('record_id')));
    }

    /** Pages with no cms_pages row of their own, which the log cannot point at. */
    public function test_a_page_without_a_log_target_still_works_for_a_super_admin(): void
    {
        $admin = $this->cmsAdmin();

        $this->actingAs($admin, 'admin')->postJson($this->cmsUrl('profile/edit'), [])->assertStatus(422);
        $this->assertSame(0, DB::table('cms_logs')->where('admin_id', $admin->id)->count());
    }
}
