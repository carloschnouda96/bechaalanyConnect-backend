<?php

namespace Tests\Feature\Cms;

use App\Models\User;
use App\Order;
use Hellotreedigital\Cms\Models\Admin;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Staff can correct a customer's typo in the recipient number, but only to a Lebanese
 * mobile in the canonical shape, and never once a supplier holds the order.
 */
class OrderRecipientPhoneEditTest extends TestCase
{
    use CreatesCatalog;

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Phone Admin';
        $admin->email = 'phone_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function order(?string $externalId = null): Order
    {
        $user = User::create([
            'username' => 'phoneedit_' . uniqid(),
            'email' => 'phoneedit_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);

        return Order::create([
            'users_id' => $user->id,
            'product_variation_id' => $this->createVariation(3.0, 3)->id,
            'quantity' => 1,
            'total_price' => 3.0,
            'statuses_id' => Order::STATUS_PENDING,
            'credits_applied_status' => Order::STATUS_PENDING,
            'recipient_phone_number' => '03123456',
            'external_order_id' => $externalId,
        ]);
    }

    private function save(Order $order, string $phone)
    {
        return $this->actingAs($this->admin(), 'admin')
            ->put('/' . config('hellotree.cms_route_prefix') . '/orders/' . $order->id, [
                'users_id' => $order->users_id,
                'product_variation_id' => $order->product_variation_id,
                'quantity' => 1,
                'total_price' => 3.0,
                'statuses_id' => Order::STATUS_PENDING,
                'recipient_phone_number' => $phone,
            ]);
    }

    public function test_a_correction_is_stored_in_the_canonical_shape(): void
    {
        $order = $this->order();

        $this->save($order, '+961 71 123 456')->assertSessionHasNoErrors();

        $this->assertSame('71123456', $order->fresh()->recipient_phone_number);
    }

    public function test_a_landline_is_refused_and_the_number_is_unchanged(): void
    {
        $order = $this->order();

        $this->save($order, '01 234 567')->assertSessionHasErrors('recipient_phone_number');

        $this->assertSame('03123456', $order->fresh()->recipient_phone_number);
    }

    public function test_the_number_is_locked_once_a_supplier_has_the_order(): void
    {
        $order = $this->order('ext-1');

        $this->save($order, '71 123 456')->assertSessionHasErrors('recipient_phone_number');

        $this->assertSame('03123456', $order->fresh()->recipient_phone_number);
    }

    public function test_saving_without_touching_the_number_still_works_for_a_locked_order(): void
    {
        $order = $this->order('ext-1');

        $this->save($order, '03123456')->assertSessionHasNoErrors();
    }
}
