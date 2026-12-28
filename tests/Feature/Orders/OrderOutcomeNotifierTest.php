<?php

namespace Tests\Feature\Orders;

use App\Jobs\SendOrderOutcomeMailJob;
use App\Models\User;
use App\Order;
use App\OrderCustomerNotification;
use App\UserNotification;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * The customer's "order complete" email goes out when the order is really delivered,
 * not when an admin flips the status: a manual product is delivered by the approval
 * itself, a supplier order when the supplier says so.
 */
class OrderOutcomeNotifierTest extends TestCase
{
    use CreatesCatalog;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.1xpanel.base_url' => 'https://1xpanel.test',
            'services.1xpanel.key' => 'SECRET-PANEL-KEY',
            'services.1xpanel.enabled' => true,
        ]);

        Mail::mailer()->getSymfonyTransport()->flush();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Outcome Admin';
        $admin->email = 'outcome_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function user(): User
    {
        return User::create([
            'username' => 'out_' . uniqid(),
            'email' => 'out_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function manualOrder(int $status = Order::STATUS_PENDING, array $extra = []): Order
    {
        return Order::create($extra + [
            'users_id' => $this->user()->id,
            'product_variation_id' => $this->createVariation(10)->id,
            'quantity' => 1,
            'total_price' => 10,
            'statuses_id' => $status,
            'credits_applied_status' => $status,
        ]);
    }

    private function supplierOrder(int $status = Order::STATUS_APPROVED, array $extra = []): Order
    {
        // A panel service is a direct recharge, not a code product (a code product that
        // completes with no code is held for staff instead of being announced).
        $variation = $this->createVariation(10, \App\Product::TYPE_USER_ID);
        $variation->forceFill(['external_id' => '1', 'external_source' => '1xpanel'])->save();

        return Order::create($extra + [
            'users_id' => $this->user()->id,
            'product_variation_id' => $variation->id,
            'recipient_user' => 'https://example.test/me',
            'quantity' => 1,
            'total_price' => 10,
            'statuses_id' => $status,
            'credits_applied_status' => $status,
            'external_source' => '1xpanel',
            'external_order_id' => '555',
            'external_status' => SupplierOrderResult::PENDING,
        ]);
    }

    private function cmsSetStatus(Order $order, int $status): void
    {
        $this->actingAs($this->admin(), 'admin')->put('/' . config('hellotree.cms_route_prefix') . '/orders/' . $order->id, [
            'users_id' => $order->users_id,
            'product_variation_id' => $order->product_variation_id,
            'quantity' => $order->quantity,
            'total_price' => $order->total_price,
            'statuses_id' => $status,
        ]);
    }

    private function mails(): \Illuminate\Support\Collection
    {
        return collect(Mail::mailer()->getSymfonyTransport()->messages());
    }

    private function rows(Order $order): \Illuminate\Support\Collection
    {
        return OrderCustomerNotification::where('order_id', $order->id)->orderBy('id')->get();
    }

    private function poll(Order $order, string $supplierStatus): void
    {
        Http::fake(['1xpanel.test/*' => Http::response(['status' => $supplierStatus, 'charge' => '1'])]);

        app(SupplierOrderFulfillment::class)->refreshStatus($order->fresh());
    }

    public function test_approving_a_manual_order_tells_the_customer_once(): void
    {
        $order = $this->manualOrder();

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);

        $this->assertSame(['order:' . $order->id . ':delivered:0'], $this->rows($order)->pluck('idempotency_key')->all());
        $this->assertCount(1, $this->mails());

        $note = UserNotification::where('users_id', $order->users_id)->sole();
        $this->assertSame('order_approved', $note->type);
        $this->assertSame('notifications.order_completed', $note->data['message_key']);

        // Saving again with no change owes nothing.
        $this->cmsSetStatus($order->fresh(), Order::STATUS_APPROVED);
        $this->assertCount(1, $this->mails());
        $this->assertCount(1, $this->rows($order));
    }

    public function test_approving_a_supplier_order_sends_nothing_until_the_supplier_delivers(): void
    {
        Queue::fake();
        $order = $this->supplierOrder(Order::STATUS_PENDING, ['external_order_id' => null, 'external_status' => null]);

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);

        $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
        $this->assertCount(0, $this->rows($order));
        $this->assertCount(0, UserNotification::where('users_id', $order->users_id)->get());
        Queue::assertNotPushed(SendOrderOutcomeMailJob::class);
    }

    public function test_a_supplier_completing_tells_the_customer_exactly_once(): void
    {
        $order = $this->supplierOrder();

        $this->poll($order, 'Completed');
        // A second poller that still saw "pending" must not repeat it.
        $stale = $order->fresh();
        $stale->external_status = SupplierOrderResult::PENDING;
        Http::fake(['1xpanel.test/*' => Http::response(['status' => 'Completed'])]);
        $stale->saveQuietly();
        app(SupplierOrderFulfillment::class)->refreshStatus($stale->fresh());

        $this->assertCount(1, $this->rows($order));
        $this->assertCount(1, $this->mails());
        $this->assertCount(1, UserNotification::where('users_id', $order->users_id)->get());
    }

    public function test_a_supplier_failure_refunds_and_sends_the_supplier_wording(): void
    {
        $order = $this->supplierOrder();

        $this->poll($order, 'Canceled');

        $fresh = $order->fresh();
        $this->assertSame(Order::STATUS_REJECTED, (int) $fresh->statuses_id);
        $this->assertSame(['order:' . $order->id . ':rejected:1'], $this->rows($order)->pluck('idempotency_key')->all());

        $messages = $this->mails();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('supplier could not deliver', (string) $messages->first()->getOriginalMessage()->getHtmlBody());

        $note = UserNotification::where('users_id', $order->users_id)->sole();
        $this->assertSame('order_cancelled', $note->type);
    }

    public function test_approve_reject_approve_tells_the_customer_each_change_once(): void
    {
        $order = $this->manualOrder();

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);
        $this->cmsSetStatus($order->fresh(), Order::STATUS_REJECTED);
        $this->cmsSetStatus($order->fresh(), Order::STATUS_APPROVED);

        $this->assertSame(
            ['order:' . $order->id . ':delivered:0', 'order:' . $order->id . ':rejected:1', 'order:' . $order->id . ':delivered:1'],
            $this->rows($order)->pluck('idempotency_key')->all()
        );
        $this->assertCount(3, $this->mails());
    }

    public function test_reapproving_a_supplier_order_that_never_delivered_sends_nothing(): void
    {
        Queue::fake();
        $order = $this->supplierOrder(Order::STATUS_REJECTED, ['credits_applied_status' => Order::STATUS_REJECTED]);

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);

        $this->assertCount(0, $this->rows($order));
        Queue::assertNotPushed(SendOrderOutcomeMailJob::class);
    }

    public function test_reapproving_a_supplier_order_that_was_delivered_late_tells_the_customer(): void
    {
        $order = $this->supplierOrder(Order::STATUS_REJECTED, [
            'credits_applied_status' => Order::STATUS_REJECTED,
            'external_status' => SupplierOrderResult::COMPLETED,
        ]);

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);

        $this->assertCount(1, $this->rows($order));
        $this->assertCount(1, $this->mails());
    }

    public function test_an_api_order_gets_no_email_but_is_still_recorded(): void
    {
        $order = $this->manualOrder(Order::STATUS_PENDING, ['source' => 'api']);

        $this->cmsSetStatus($order, Order::STATUS_APPROVED);

        $this->assertCount(1, $this->rows($order));
        $this->assertCount(0, $this->mails());
    }

    public function test_the_mail_job_sends_once_even_when_it_runs_twice(): void
    {
        $order = $this->manualOrder(Order::STATUS_PENDING);
        $this->cmsSetStatus($order, Order::STATUS_APPROVED);
        $row = $this->rows($order)->first();
        $this->assertNotNull($row->mailed_at);

        (new SendOrderOutcomeMailJob($row->id))->handle();

        $this->assertCount(1, $this->mails());
    }

    public function test_marking_delivered_by_hand_records_completion_and_tells_the_customer(): void
    {
        $order = $this->supplierOrder();

        $done = app(SupplierOrderFulfillment::class)->markCompleted($order, 'admin_mark_delivered', true, null, '<ul><li>CODE-1</li></ul>');

        $this->assertTrue($done);
        $this->assertSame(SupplierOrderResult::COMPLETED, $order->fresh()->external_status);
        $this->assertStringContainsString('CODE-1', (string) $order->fresh()->code);
        $this->assertCount(1, $this->mails());

        // Already delivered: a second click changes nothing.
        $this->assertFalse(app(SupplierOrderFulfillment::class)->markCompleted($order->fresh(), 'admin_mark_delivered'));
        $this->assertCount(1, $this->mails());
    }

    public function test_a_delivery_recorded_on_a_rejected_order_sends_nothing_yet(): void
    {
        $order = $this->supplierOrder(Order::STATUS_REJECTED, ['credits_applied_status' => Order::STATUS_REJECTED]);

        app(SupplierOrderFulfillment::class)->markCompleted($order, 'bycel_claim');

        $this->assertSame(SupplierOrderResult::COMPLETED, $order->fresh()->external_status);
        $this->assertCount(0, $this->rows($order));
        $this->assertCount(0, $this->mails());
    }

    private function url(string $path): string
    {
        return '/' . config('hellotree.cms_route_prefix') . $path;
    }

    public function test_bulk_approve_with_notify_off_sends_nothing_to_the_customer(): void
    {
        $orders = collect(range(1, 3))->map(fn () => $this->manualOrder());

        $this->actingAs($this->admin(), 'admin')->put($this->url('/orders/bulk-status'), [
            'ids' => $orders->pluck('id')->implode(','),
            'statuses_id' => Order::STATUS_APPROVED,
            'notify_customer' => 0,
        ]);

        foreach ($orders as $order) {
            $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
            $row = $this->rows($order)->sole();
            $this->assertFalse($row->notify_customer);
            $this->assertCount(0, UserNotification::where('users_id', $order->users_id)->get());
        }
        $this->assertCount(0, $this->mails());

        // A later automatic event on the same key must not mail either: the stored toggle governs.
        app(\App\Services\Orders\OrderOutcomeNotifier::class)->delivered($orders->first()->id, 'supplier_completed');
        $this->assertCount(0, $this->mails());
    }

    public function test_the_mark_delivered_route_wraps_codes_and_respects_the_toggle(): void
    {
        $order = $this->supplierOrder(Order::STATUS_APPROVED, ['external_order_id' => 'parked-abc']);

        $this->actingAs($this->admin(), 'admin')->put($this->url('/supplier-health/orders/' . $order->id . '/mark-delivered'), [
            'notify_customer' => 0,
            'reason' => 'Supplier confirmed by phone',
            'code' => "AAA-111\n<b>BBB</b>",
        ])->assertRedirect();

        $fresh = $order->fresh();
        $this->assertSame(SupplierOrderResult::COMPLETED, $fresh->external_status);
        $this->assertStringContainsString('<li>AAA-111</li>', $fresh->code);
        $this->assertStringContainsString('<li>&lt;b&gt;BBB&lt;/b&gt;</li>', $fresh->code);
        $this->assertCount(0, $this->mails());
        $this->assertFalse($this->rows($order)->sole()->notify_customer);
    }

    public function test_mark_delivered_refuses_an_order_that_is_not_waiting_on_its_supplier(): void
    {
        $rejected = $this->supplierOrder(Order::STATUS_REJECTED, ['credits_applied_status' => Order::STATUS_REJECTED]);
        $failed = $this->supplierOrder(Order::STATUS_APPROVED, ['external_status' => SupplierOrderResult::FAILED]);

        foreach ([$rejected, $failed] as $order) {
            $this->actingAs($this->admin(), 'admin')->put($this->url('/supplier-health/orders/' . $order->id . '/mark-delivered'), [
                'notify_customer' => 1,
                'reason' => 'x',
            ]);
            $this->assertNotSame(SupplierOrderResult::COMPLETED, $order->fresh()->external_status);
        }
        $this->assertCount(0, $this->mails());
    }

    public function test_a_delivered_order_can_no_longer_be_rejected(): void
    {
        $order = $this->supplierOrder(Order::STATUS_APPROVED, ['external_status' => SupplierOrderResult::COMPLETED]);

        $this->cmsSetStatus($order, Order::STATUS_REJECTED);

        $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
    }

    public function test_the_retry_command_requeues_only_mail_that_gave_up(): void
    {
        $gaveUp = OrderCustomerNotification::create([
            'order_id' => $this->manualOrder(Order::STATUS_APPROVED)->id, 'kind' => 'delivered', 'idempotency_key' => 'k:gaveup',
            'trigger' => 'admin_approve', 'mail_queued_at' => now()->subHour(), 'mail_error' => 'RuntimeException', 'mail_attempts' => 5,
        ]);
        $waiting = OrderCustomerNotification::create([
            'order_id' => $this->manualOrder(Order::STATUS_APPROVED)->id, 'kind' => 'delivered', 'idempotency_key' => 'k:waiting',
            'trigger' => 'admin_approve', 'mail_queued_at' => now()->subMinutes(5), 'mail_attempts' => 1,
        ]);

        Queue::fake();
        $this->artisan('orders:outcome-mail:retry')->assertSuccessful();

        Queue::assertPushed(SendOrderOutcomeMailJob::class, 1);
        Queue::assertPushed(SendOrderOutcomeMailJob::class, fn ($job) => $job->notificationId === $gaveUp->id);
        $this->assertNull($gaveUp->fresh()->mail_error);
        $this->assertSame(1, (int) $waiting->fresh()->mail_attempts);
    }

    public function test_supplier_health_shows_the_mark_delivered_form_for_a_parked_order(): void
    {
        $order = $this->supplierOrder(Order::STATUS_APPROVED, ['external_order_id' => 'parked-xyz']);

        $this->actingAs($this->admin(), 'admin')
            ->get($this->url('/supplier-health'))
            ->assertOk()
            ->assertSee('/supplier-health/orders/' . $order->id . '/mark-delivered', false)
            ->assertSee('Notify customer');
    }
}
