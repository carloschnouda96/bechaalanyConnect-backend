<?php

namespace Tests\Feature\Suppliers;

use App\CreditLedgerEntry;
use App\Jobs\FulfillSupplierOrderJob;
use App\Models\User;
use App\Order;
use App\OrderCustomerNotification;
use App\Product;
use App\Services\Credits\CreditLedger;
use App\Services\Suppliers\SupplierOrderFulfillment;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * The supplier's refusal and the customer's refund are two commits. When the second one fails
 * (a deadlock, a lock timeout, a killed worker) the order is `failed` and still Approved, and
 * nothing used to look at it again: the customer stayed charged (QA CR-003).
 */
class UnrefundedFailureTest extends TestCase
{
    use CreatesCatalog;

    private array $criticals = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.swift.base_url' => 'https://swift.test', 'services.swift.key' => 'k', 'services.swift.enabled' => true]);
        Log::listen(function ($m) {
            if ($m->level === 'critical') {
                $this->criticals[] = $m->message . ' ' . json_encode($m->context);
            }
        });
    }

    /** An approved, charged order the supplier refused, whose refund did not go through. */
    private function unrefunded(array $extra = [], string $source = 'swift'): Order
    {
        $user = User::create([
            'username' => 'unref_' . uniqid(), 'email' => 'unref_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1, 'credits_balance' => 0,
            'total_purchases' => 10, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $variation = $this->createVariation(10.00, Product::TYPE_USER_ID);
        $variation->forceFill(['external_source' => $source, 'external_id' => '1'])->save();

        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $variation->id, 'quantity' => 1,
            'total_price' => 10, 'recipient_user' => 'player1',
            'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
        ]);
        $order->forceFill($extra + [
            'external_source' => $source, 'external_order_id' => '9001', 'external_status' => 'failed',
            'supplier_sent_at' => now()->subHour(),
        ])->save();

        return $order->fresh();
    }

    /** [order status, balance, supplier_refund rows, customer notices] */
    private function outcome(Order $order): array
    {
        return [
            (int) $order->fresh()->statuses_id,
            (float) User::find($order->users_id)->credits_balance,
            CreditLedgerEntry::where('user_id', $order->users_id)->where('reason', CreditLedgerEntry::REASON_SUPPLIER_REFUND)->count(),
            OrderCustomerNotification::where('order_id', $order->id)->where('kind', 'rejected')->count(),
        ];
    }

    private const REFUNDED = [Order::STATUS_REJECTED, 10.0, 1, 1];
    private const UNTOUCHED = [Order::STATUS_APPROVED, 0.0, 0, 0];

    private function failNextLedgerWrite(): void
    {
        $fail = true;
        CreditLedgerEntry::creating(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('Lock wait timeout exceeded');
            }
        });
    }

    private function adjustByHand(Order $order, float $amount): void
    {
        DB::transaction(fn () => CreditLedger::record(
            User::where('id', $order->users_id)->lockForUpdate()->first(),
            $amount,
            CreditLedgerEntry::REASON_ADMIN_ADJUSTMENT,
            null,
            ['reason' => 'by hand']
        ));
    }

    private function health(): string
    {
        $admin = new Admin();
        $admin->forceFill(['name' => 'Unref', 'email' => 'unref_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'admin_role_id' => null])->save();
        Http::fake(['*' => Http::response(['balance' => '5', 'currency' => 'USD'])]);

        return $this->actingAs($admin->refresh(), 'admin')->get('/admin/supplier-health')->assertOk()->getContent();
    }

    public function test_a_refund_that_failed_once_is_paid_on_the_next_run(): void
    {
        $order = $this->unrefunded(['external_status' => 'pending']);
        Http::fake(['*' => Http::response(['status' => 'Canceled'])]);
        $this->failNextLedgerWrite();

        Artisan::call('swift:check-orders');
        $this->assertSame('failed', $order->fresh()->external_status, 'precondition');
        $this->assertSame(self::UNTOUCHED, $this->outcome($order), 'precondition');
        $this->assertNotEmpty(array_filter($this->criticals, fn ($m) => str_contains($m, 'refund') && str_contains($m, (string) $order->id)), 'the failed refund was not logged');

        $this->assertSame(0, Artisan::call('orders:retry-refunds'));

        $this->assertSame(self::REFUNDED, $this->outcome($order));
        $this->assertSame(Order::STATUS_REJECTED, (int) $order->fresh()->credits_applied_status);
    }

    public function test_running_it_twice_refunds_once(): void
    {
        $order = $this->unrefunded();

        Artisan::call('orders:retry-refunds');
        Artisan::call('orders:retry-refunds');

        $this->assertSame(self::REFUNDED, $this->outcome($order));
    }

    public function test_it_also_runs_for_a_switched_off_and_an_unconfigured_supplier(): void
    {
        config(['services.swift.enabled' => false, 'services.yassen.enabled' => true, 'services.yassen.token' => '']);
        $off = $this->unrefunded();
        $unconfigured = $this->unrefunded([], 'yassen');

        Artisan::call('orders:retry-refunds');

        $this->assertSame(self::REFUNDED, $this->outcome($off));
        $this->assertSame(self::REFUNDED, $this->outcome($unconfigured));
    }

    public function test_a_delivered_order_is_never_refunded(): void
    {
        $delivered = $this->unrefunded(['external_status' => 'completed']);
        // Read as failed, recorded as delivered before the refund got the row.
        $raced = $this->unrefunded();
        $copy = $raced->fresh();
        Order::whereKey($raced->id)->update(['external_status' => 'completed']);

        Artisan::call('orders:retry-refunds');
        $this->assertFalse(app(SupplierOrderFulfillment::class)->retryRefund($copy));

        $this->assertSame(self::UNTOUCHED, $this->outcome($delivered));
        $this->assertSame(self::UNTOUCHED, $this->outcome($raced));
    }

    public function test_an_order_from_before_the_sent_time_existed_is_listed_not_refunded(): void
    {
        $order = $this->unrefunded(['supplier_sent_at' => null]);

        Artisan::call('orders:retry-refunds');

        $this->assertSame(self::UNTOUCHED, $this->outcome($order));
        $this->assertNotEmpty(array_filter($this->criticals, fn ($m) => str_contains($m, (string) $order->id)), 'nobody is told');
        $this->assertStringContainsString('orders/' . $order->id . '/edit', $this->health());
    }

    /** Staff gave the money back on the balance page: the command must not pay again. */
    public function test_a_customer_credited_by_hand_since_is_listed_not_refunded(): void
    {
        $order = $this->unrefunded();
        $this->adjustByHand($order, 10);

        Artisan::call('orders:retry-refunds');

        $this->assertSame([Order::STATUS_APPROVED, 10.0, 0, 0], $this->outcome($order));
        $html = $this->health();
        $this->assertStringContainsString('orders/' . $order->id . '/edit', $html);
        $this->assertStringContainsString('credited by hand', $html);
    }

    /** A credit from before this order was sent says nothing about it, and neither does a debit. */
    public function test_an_unrelated_hand_adjustment_does_not_hold_the_refund(): void
    {
        $earlier = $this->unrefunded();
        $this->adjustByHand($earlier, 5);
        CreditLedgerEntry::where('user_id', $earlier->users_id)->update(['created_at' => now()->subDay()]);
        $this->adjustByHand($earlier, -2);

        Artisan::call('orders:retry-refunds');

        $this->assertSame([Order::STATUS_REJECTED, 13.0, 1, 1], $this->outcome($earlier));
    }

    public function test_one_order_that_keeps_failing_does_not_stop_the_others(): void
    {
        $bad = $this->unrefunded();
        $good = $this->unrefunded();
        CreditLedgerEntry::creating(function ($e) use ($bad) {
            if ((int) $e->user_id === (int) $bad->users_id) {
                throw new \RuntimeException('still broken');
            }
        });

        $this->assertSame(1, Artisan::call('orders:retry-refunds'));

        $this->assertSame(self::UNTOUCHED, $this->outcome($bad));
        $this->assertSame(self::REFUNDED, $this->outcome($good));
        $this->assertNotEmpty(array_filter($this->criticals, fn ($m) => str_contains($m, (string) $bad->id)));
    }

    /** The queue runs the job again after the refund threw. That must refund, not buy again. */
    public function test_a_second_attempt_of_the_job_refunds_and_never_buys_again(): void
    {
        Http::fake(['*' => Http::response(['order' => 77])]);
        $order = $this->unrefunded(['external_order_id' => null]);

        (new FulfillSupplierOrderJob($order->id))->handle(app(SupplierOrderFulfillment::class));

        Http::assertNothingSent();
        $this->assertSame(self::REFUNDED, $this->outcome($order));
    }

    public function test_retry_on_supplier_health_does_not_send_a_refused_order_again(): void
    {
        Queue::fake();
        $order = $this->unrefunded(['external_order_id' => null, 'supplier_sent_at' => null]);
        $this->health();

        $this->put('/admin/supplier-health/retry/' . $order->id)->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'refused'));

        Queue::assertNothingPushed();
        $this->assertSame(self::UNTOUCHED, $this->outcome($order));
    }

    public function test_supplier_health_lists_an_unrefunded_order_with_no_supplier_id(): void
    {
        $order = $this->unrefunded(['external_order_id' => null]);

        $html = $this->health();

        $this->assertStringContainsString('orders/' . $order->id . '/edit', $html);
        $this->assertStringContainsString('has not been refunded', $html);
        // Neither can be right for an order the supplier refused.
        $this->assertStringNotContainsString('supplier-health/retry/' . $order->id . '"', $html);
        $this->assertStringNotContainsString('supplier-health/orders/' . $order->id . '/mark-delivered', $html);
    }

    /** `not like` drops NULL, so a flagged order with no supplier id raised no alarm. */
    public function test_the_hourly_alarm_includes_an_order_with_no_supplier_id(): void
    {
        Http::fake(['*' => Http::response(['status' => 'Pending'])]);
        $order = $this->unrefunded(['external_order_id' => null, 'external_status' => 'pending', 'supplier_sent_at' => now()->subDays(4)]);

        Artisan::call('swift:check-orders');

        $this->assertNotEmpty(array_filter($this->criticals, fn ($m) => str_contains($m, 'waiting for a person') && str_contains($m, (string) $order->id)));
    }

    public function test_the_http_cron_retries_refunds_with_no_supplier_switched_on(): void
    {
        config(['services.cron.token' => 'test-cron-token', 'services.swift.enabled' => false]);
        $order = $this->unrefunded();

        $this->withHeader('X-Cron-Token', 'test-cron-token')->getJson('/api/cron/suppliers/check-orders')->assertOk();

        $this->assertSame(self::REFUNDED, $this->outcome($order));
    }
}
