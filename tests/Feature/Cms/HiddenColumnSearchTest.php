<?php

namespace Tests\Feature\Cms;

use App\Models\User;
use App\Order;
use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * The vendor list search runs LIKE over every text-like field, hidden or not. A role that can
 * only browse Orders could confirm what an order cost, or a fragment of the supplier's raw
 * reply, from whether a row came back. Search is held to the columns the list shows.
 */
class HiddenColumnSearchTest extends TestCase
{
    use CreatesCatalog;

    private function admin(bool $super = false): Admin
    {
        $roleId = null;
        if (! $super) {
            $role = new AdminRole();
            $role->title = 'Viewer ' . uniqid();
            $role->save();
            $permission = new AdminRolePermission();
            $permission->admin_role_id = $role->id;
            $permission->cms_page_id = CmsPage::where('route', 'orders')->firstOrFail()->id;
            $permission->browse = 1;
            foreach (['read', 'edit', 'add', 'delete'] as $right) {
                $permission->{$right} = 0;
            }
            $permission->save();
            $roleId = $role->id;
        }
        $admin = new Admin();
        $admin->forceFill(['name' => 'Viewer', 'email' => 'viewer_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'admin_role_id' => $roleId])->save();

        return $admin->refresh();
    }

    private function order(): Order
    {
        $user = User::create([
            'username' => 'hcs_' . uniqid(), 'email' => 'hcs_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'),
            'email_verified' => 1, 'credits_balance' => 0, 'total_purchases' => 0, 'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $order = new Order();
        $order->forceFill([
            'users_id' => $user->id,
            'product_variation_id' => $this->createVariation(5.00)->id,
            'quantity' => 1,
            'total_price' => 5,
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
            'recipient_user' => 'shownqq' . uniqid(),
            'cost_total' => '4.271828',
            'external_response' => ['note' => 'hiddenfragmentzz'],
        ])->save();

        return $order;
    }

    public function test_a_browse_only_role_cannot_search_hidden_columns(): void
    {
        $order = $this->order();
        $admin = $this->admin();

        foreach (['hiddenfragmentzz', '4.271828'] as $term) {
            $this->actingAs($admin, 'admin')->get('/admin/orders?custom_search=' . $term)->assertOk()->assertDontSee($order->recipient_user);
        }
    }

    public function test_search_still_finds_rows_by_a_column_the_list_shows(): void
    {
        $order = $this->order();

        $this->actingAs($this->admin(), 'admin')->get('/admin/orders?custom_search=' . $order->recipient_user)
            ->assertOk()->assertSee($order->recipient_user);
    }

    public function test_the_narrowing_does_not_leak_into_other_queries(): void
    {
        $order = $this->order();
        $this->actingAs($this->admin(), 'admin')->get('/admin/orders?custom_search=nothingmatchesthis')->assertOk();

        $this->assertNotNull(Order::find($order->id));
    }

    public function test_a_super_admin_can_still_search_every_column(): void
    {
        $order = $this->order();

        $this->actingAs($this->admin(true), 'admin')->get('/admin/orders?custom_search=hiddenfragmentzz')
            ->assertOk()->assertSee($order->recipient_user);
    }
}
