<?php

namespace Tests\Feature\Orders;

use App\CreditsTransfer;
use App\CreditsType;
use App\Models\User;
use App\Order;
use App\OrderCustomerNotification;
use App\ProductsVariation;
use App\Services\Suppliers\Connectors\YassenConnector;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;
use App\Support\CmsRecordVersion;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * A supplier answer and a staff action can arrive for the same order at the same moment, and a
 * CMS form can be saved long after it was opened. In every case the later writer must act on
 * the order as it is now, not as it was when that writer first read it (QA OM-002, OM-003,
 * OM-006, OM-007, OM-010, OM-012).
 */
class OrderStatusRaceTest extends TestCase
{
    use CreatesCatalog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Race Admin';
        $admin->email = 'race_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function user(float $balance = 0): User
    {
        return User::create([
            'username' => 'race_' . uniqid(),
            'email' => 'race_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => $balance,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function url(string $path): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/' . $path;
    }

    private function supplierOrder(User $user, array $extra = []): Order
    {
        $variation = $this->createVariation(10, \App\Product::TYPE_USER_ID);
        $variation->forceFill(['external_source' => 'yassen', 'external_id' => 'svc-' . uniqid()])->save();

        return Order::create($extra + [
            'users_id' => $user->id,
            'product_variation_id' => $variation->id,
            'quantity' => 1,
            'total_price' => 10,
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
            'external_source' => 'yassen',
        ])->fresh();
    }

    /** Stands in for Yassen. `$during` runs while the supplier request is open. */
    private function fakeSupplier(string $answer, ?\Closure $during = null): \stdClass
    {
        $state = (object) ['answer' => $answer, 'during' => $during, 'calls' => 0, 'code' => null];

        $this->app->instance(YassenConnector::class, new class($state) implements SupplierConnector {
            public function __construct(private \stdClass $state) {}
            public function key(): string { return 'yassen'; }
            public function isEnabled(): bool { return true; }
            public function isConfigured(): bool { return true; }
            public function fetchCatalog(): array { return []; }
            public function placeOrder(Order $order, ProductsVariation $variation): SupplierOrderResult
            {
                return $this->answer($order, 'ext-' . $order->id);
            }
            public function checkOrder(Order $order): SupplierOrderResult
            {
                return $this->answer($order, (string) $order->external_order_id);
            }
            public function balance(): ?float { return null; }
            private function answer(Order $order, string $id): SupplierOrderResult
            {
                $this->state->calls++;
                if ($this->state->during) {
                    ($this->state->during)($order);
                }

                if ($this->state->code !== null) {
                    $order->code = $this->state->code;
                }

                return new SupplierOrderResult($id, $this->state->answer, ['state' => 'done']);
            }
        });

        return $state;
    }

    /** @return string[] */
    private function criticals(): \ArrayObject
    {
        $seen = new \ArrayObject();
        Log::listen(function ($m) use ($seen) {
            if ($m->level === 'critical') {
                $seen[] = $m->message;
            }
        });

        return $seen;
    }

    private function markDelivered(Order $order, ?string $code = 'PIN-1'): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("supplier-health/orders/{$order->id}/mark-delivered"), [
                'notify_customer' => 0, 'reason' => 'customer confirmed', 'code' => $code,
            ])->assertRedirect();
    }

    // --- Supplier answer against a staff action -------------------------------------

    public function test_a_failed_answer_after_staff_marked_the_order_delivered_refunds_nothing(): void
    {
        $user = $this->user();
        $order = $this->supplierOrder($user, ['external_order_id' => '77', 'external_status' => 'pending']);
        $criticals = $this->criticals();
        $this->fakeSupplier(SupplierOrderResult::FAILED, fn (Order $o) => $this->markDelivered($o));

        app(SupplierOrderFulfillment::class)->refreshStatus($order);

        $fresh = $order->fresh();
        $this->assertSame(SupplierOrderResult::COMPLETED, $fresh->external_status, 'the recorded delivery was overwritten');
        $this->assertSame(Order::STATUS_APPROVED, (int) $fresh->statuses_id);
        $this->assertSame('<ul><li>PIN-1</li></ul>', $fresh->getRawOriginal('code'));
        $this->assertEquals(0.0, (float) $user->fresh()->credits_balance, 'a delivered order was refunded');
        $this->assertNotEmpty(array_filter((array) $criticals, fn ($m) => str_contains($m, 'already recorded as delivered')), 'nobody is told the supplier disagrees');
    }

    // Staff typed a code and the supplier delivers its own in the same moment (VER2-005). The
    // customer was already given the first one, and the shop has now paid for the second.

    public function test_a_supplier_code_never_replaces_the_one_staff_typed(): void
    {
        $order = $this->supplierOrder($this->user(), ['external_order_id' => '77', 'external_status' => 'pending']);
        $criticals = $this->criticals();
        $this->fakeSupplier(SupplierOrderResult::COMPLETED, fn (Order $o) => $this->markDelivered($o, 'STAFF-CODE'))->code = '<ul><li>SUPPLIER-CODE</li></ul>';

        app(SupplierOrderFulfillment::class)->refreshStatus($order);

        $fresh = $order->fresh();
        $this->assertSame('<ul><li>STAFF-CODE</li></ul>', $fresh->getRawOriginal('code'));
        $this->assertStringContainsString('SUPPLIER-CODE', json_encode($fresh->external_response), 'the code we paid for is lost');
        $this->assertSame('done', $fresh->external_response['state'] ?? null);
        $told = array_values(array_filter((array) $criticals, fn ($m) => str_contains($m, 'second code')));
        $this->assertCount(1, $told, 'nobody is told');
        $this->assertStringNotContainsString('CODE', $told[0]);
    }

    public static function samePin(): array
    {
        return [['PIN-1'], ['PIN 1'], ['Code: P I N 1']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('samePin')]
    public function test_the_same_code_from_both_sides_raises_nothing(string $typed): void
    {
        $order = $this->supplierOrder($this->user(), ['external_order_id' => '77', 'external_status' => 'pending']);
        $criticals = $this->criticals();
        $this->fakeSupplier(SupplierOrderResult::COMPLETED, fn (Order $o) => $this->markDelivered($o, $typed))->code = "<ul>\n<li> PIN-1 </li></ul>";

        app(SupplierOrderFulfillment::class)->refreshStatus($order);

        $this->assertSame("<ul><li>{$typed}</li></ul>", $order->fresh()->getRawOriginal('code'));
        $this->assertArrayNotHasKey('unused_code', (array) $order->fresh()->external_response);
        $this->assertCount(0, $criticals);
    }

    public function test_a_supplier_code_is_kept_when_staff_typed_none(): void
    {
        $order = $this->supplierOrder($this->user(), ['external_order_id' => '77', 'external_status' => 'pending']);
        $this->fakeSupplier(SupplierOrderResult::COMPLETED, fn (Order $o) => $this->markDelivered($o, null))->code = '<ul><li>SUPPLIER-CODE</li></ul>';

        app(SupplierOrderFulfillment::class)->refreshStatus($order);

        $this->assertSame('<ul><li>SUPPLIER-CODE</li></ul>', $order->fresh()->getRawOriginal('code'));
    }

    public function test_a_completed_answer_after_staff_rejected_during_the_purchase_is_reported(): void
    {
        $user = $this->user();
        $order = $this->supplierOrder($user);
        $criticals = $this->criticals();
        $this->fakeSupplier(SupplierOrderResult::COMPLETED, function (Order $o) {
            // What the CMS rejection leaves behind: status and ledger both Rejected.
            Order::whereKey($o->id)->update(['statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED]);
        });

        app(SupplierOrderFulfillment::class)->fulfill($order);

        $this->assertSame(SupplierOrderResult::COMPLETED, $order->fresh()->external_status);
        $this->assertSame(Order::STATUS_REJECTED, (int) $order->fresh()->statuses_id);
        $this->assertNotEmpty(array_filter((array) $criticals, fn ($m) => str_contains($m, 'completed after the order was rejected')), 'we paid the supplier for a refunded order and nobody is told');
    }

    public function test_an_order_marked_delivered_is_never_bought_afterwards(): void
    {
        $user = $this->user();
        $order = $this->supplierOrder($user); // approved, never placed: no supplier id
        $state = $this->fakeSupplier(SupplierOrderResult::FAILED);

        $this->markDelivered($order);
        app(SupplierOrderFulfillment::class)->fulfill($order->fresh());
        // The job keeps the copy of the order it loaded before staff acted.
        app(SupplierOrderFulfillment::class)->fulfill($order);

        $this->assertSame(0, $state->calls, 'a delivered order was sent to the supplier');
        $this->assertSame(SupplierOrderResult::COMPLETED, $order->fresh()->external_status);
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
        $this->assertEquals(0.0, (float) $user->fresh()->credits_balance);
    }

    // --- A refused change against a colleague's change -------------------------------

    public function test_undoing_a_refused_approval_does_not_undo_a_colleagues_settled_approval(): void
    {
        $user = $this->user(0); // cannot cover the re-debit
        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $this->createVariation(10)->id, 'quantity' => 1,
            'total_price' => 10, 'statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED,
        ]);

        // Between this admin's refusal and its undo, a colleague's approval settles.
        $done = false;
        Event::listen(TransactionRolledBack::class, function () use ($order, &$done) {
            if (!$done) {
                $done = true;
                Order::whereKey($order->id)->update(['statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED]);
            }
        });

        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("orders/{$order->id}"), ['statuses_id' => Order::STATUS_APPROVED])
            ->assertSessionHasErrors('statuses_id');

        $this->assertTrue($done, 'the refusal never happened, so this test proved nothing');
        $fresh = $order->fresh();
        $this->assertSame((int) $fresh->credits_applied_status, (int) $fresh->statuses_id, 'the order shows a status its money does not match');
    }

    public function test_a_delivery_that_crossed_a_refused_rejection_is_still_announced(): void
    {
        // The supplier completed while the CMS had briefly written Rejected, so the engine sent
        // no notice. The rejection is then refused and the order ends Approved and delivered.
        $order = $this->supplierOrder($this->user(), ['external_order_id' => '77', 'external_status' => 'completed']);
        $notices = fn () => OrderCustomerNotification::where('order_id', $order->id)->where('kind', OrderCustomerNotification::KIND_DELIVERED)->count();
        $this->assertSame(0, $notices());

        $admin = $this->actingAs($this->admin(), 'admin');
        $admin->put($this->url("orders/{$order->id}"), ['statuses_id' => Order::STATUS_REJECTED])->assertSessionHasErrors('statuses_id');

        $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
        $this->assertSame(1, $notices(), 'the customer was never told the order arrived');

        // A second refused attempt does not announce it twice.
        $admin->put($this->url("orders/{$order->id}"), ['statuses_id' => Order::STATUS_REJECTED])->assertSessionHasErrors('statuses_id');
        $this->assertSame(1, $notices());
    }

    // --- A form opened before the record changed ------------------------------------

    public function test_the_order_form_carries_the_version_it_was_loaded_at(): void
    {
        $order = $this->supplierOrder($this->user());

        $html = $this->actingAs($this->admin(), 'admin')->get($this->url("orders/{$order->id}/edit"))->assertOk()->getContent();

        $this->assertStringContainsString(CmsRecordVersion::of($order->fresh()), $html);
    }

    public function test_a_form_opened_before_the_code_arrived_cannot_erase_it(): void
    {
        $user = $this->user();
        $order = $this->supplierOrder($user, ['external_order_id' => '77', 'external_status' => 'pending']);
        $opened = CmsRecordVersion::of($order);

        // The supplier delivers while the form is open.
        app(SupplierOrderFulfillment::class)->recordDelivery($order, '<ul><li>PIN-9</li></ul>');

        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("orders/{$order->id}"), [
                'users_id' => $order->users_id, 'product_variation_id' => $order->product_variation_id, 'quantity' => 1,
                'total_price' => 10, 'statuses_id' => Order::STATUS_APPROVED, 'code' => '',
                'record_version' => $opened,
            ])
            ->assertSessionHasErrors('record_version');

        $this->assertSame('<ul><li>PIN-9</li></ul>', $order->fresh()->getRawOriginal('code'));
    }

    public function test_a_form_opened_before_a_colleagues_rejection_cannot_charge_the_customer_again(): void
    {
        $user = $this->user(10); // already refunded by the colleague
        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $this->createVariation(10)->id, 'quantity' => 1,
            'total_price' => 10, 'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING,
            'recipient_user' => 'player-1',
        ]);
        $opened = CmsRecordVersion::of($order->fresh());

        Order::whereKey($order->id)->update(['statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED]);

        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("orders/{$order->id}"), [
                'users_id' => $order->users_id, 'product_variation_id' => $order->product_variation_id, 'quantity' => 1,
                'total_price' => 10, 'statuses_id' => Order::STATUS_PENDING, 'recipient_user' => 'player-2',
                'record_version' => $opened,
            ])
            ->assertSessionHasErrors('record_version');

        $this->assertSame(Order::STATUS_REJECTED, (int) $order->fresh()->statuses_id);
        $this->assertEquals(10.0, (float) $user->fresh()->credits_balance, 'the refunded customer was charged again');
    }

    public function test_a_form_at_the_current_version_still_saves(): void
    {
        $user = $this->user();
        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $this->createVariation(10)->id, 'quantity' => 1,
            'total_price' => 10, 'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("orders/{$order->id}"), [
                'users_id' => $order->users_id, 'product_variation_id' => $order->product_variation_id, 'quantity' => 1,
                'total_price' => 10, 'statuses_id' => Order::STATUS_REJECTED,
                'record_version' => CmsRecordVersion::of($order->fresh()),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(Order::STATUS_REJECTED, (int) $order->fresh()->statuses_id);
        $this->assertEquals(10.0, (float) $user->fresh()->credits_balance);
    }

    public function test_a_topup_form_opened_before_a_colleagues_approval_cannot_take_the_credit_back(): void
    {
        $user = $this->user(25); // credited by the colleague's approval
        $transfer = CreditsTransfer::create([
            'users_id' => $user->id, 'amount' => 25,
            'credits_types_id' => CreditsType::create(['slug' => 'race-' . uniqid()])->id,
            'statuses_id' => CreditsTransfer::STATUS_PENDING, 'credits_applied_status' => CreditsTransfer::STATUS_PENDING,
            'receipt_image' => 'receipts/x.png',
        ]);
        $opened = CmsRecordVersion::of($transfer->fresh());

        CreditsTransfer::whereKey($transfer->id)->update(['statuses_id' => CreditsTransfer::STATUS_APPROVED, 'credits_applied_status' => CreditsTransfer::STATUS_APPROVED]);

        $this->actingAs($this->admin(), 'admin')
            ->put($this->url("credits-transfer/{$transfer->id}"), [
                'users_id' => $user->id, 'amount' => 25, 'credits_types_id' => $transfer->credits_types_id,
                'statuses_id' => CreditsTransfer::STATUS_PENDING, 'record_version' => $opened,
            ])
            ->assertSessionHasErrors('record_version');

        $this->assertSame(CreditsTransfer::STATUS_APPROVED, (int) $transfer->fresh()->statuses_id);
        $this->assertEquals(25.0, (float) $user->fresh()->credits_balance, 'the credit was taken back');
    }

    public function test_the_topup_form_carries_the_version_it_was_loaded_at(): void
    {
        $transfer = CreditsTransfer::create([
            'users_id' => $this->user()->id, 'amount' => 25,
            'credits_types_id' => CreditsType::create(['slug' => 'race-' . uniqid()])->id,
            'statuses_id' => CreditsTransfer::STATUS_PENDING, 'credits_applied_status' => CreditsTransfer::STATUS_PENDING,
            'receipt_image' => 'receipts/x.png',
        ]);

        $html = $this->actingAs($this->admin(), 'admin')->get($this->url("credits-transfer/{$transfer->id}/edit"))->assertOk()->getContent();

        $this->assertStringContainsString(CmsRecordVersion::of($transfer->fresh()), $html);
    }
}
