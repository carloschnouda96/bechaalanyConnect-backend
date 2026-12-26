<?php

namespace Tests\Feature\Suppliers;

use App\BycelPurchase;
use App\Models\User;
use App\Order;
use App\Services\Bycel\BycelPurchaseLedger;
use App\Services\Suppliers\OrdersNeedingStaff;
use App\Services\Suppliers\SupplierApiException;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * What staff record while a Bycel purchase is being prepared or sent must survive it. The
 * connector wrote and cleared the order's supplier columns with no condition, so a delivery
 * recorded in between was erased and the retry bought the product a second time.
 */
class BycelStaffDecisionRaceTest extends TestCase
{
    use CreatesCatalog;

    private int $purchases = 0;

    /** Run while the named Bycel request is open, once. */
    private ?\Closure $during = null;
    private string $duringPath = '';

    private int $answer = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.bycel.base_url' => 'https://bycel.test',
            'services.bycel.key' => 'k',
            'services.bycel.enabled' => true,
            'services.bycel.claim_attempts' => 1,
        ]);
        Cache::forget('bycel:product_list');

        // The real openIntent() refuses to run inside a transaction, which every test is.
        $this->app->bind(BycelPurchaseLedger::class, fn () => new class extends BycelPurchaseLedger {
            public function openIntent(Order $order, string $family, string $productId, array $snapshot, int $watermark, ?string $recipient = null): BycelPurchase
            {
                return DB::transaction(fn () => $this->writeIntent($order, $family, $productId, $snapshot, $watermark, $recipient, (string) $order->external_order_uuid));
            }
        });
        $this->app->forgetInstance(SupplierRegistry::class);

        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($this->during && str_contains($path, $this->duringPath)) {
                [$run, $this->during] = [$this->during, null];
                $run();
            }

            if (str_contains($path, 'product_list')) {
                return Http::response([[
                    'ProductId' => '11', 'ProductName' => 'Alfa 5', 'BuyVoucherEnabled' => 'E',
                    'DirectRechargeEnabled' => 'E', 'IsActive' => true, 'MaxSalesQtyPerDay' => 0,
                ]]);
            }
            if (str_contains($path, 'last_pin_report')) {
                return Http::response([['MerchantPurchaseId' => 100]]);
            }

            $this->purchases++;

            return $this->answer === 200
                ? Http::response([['Result' => 'OK']])
                : Http::response([['Result' => 'refused']], $this->answer);
        });
    }

    private function order(string $family): Order
    {
        $variation = $this->createVariation(25.00);
        $variation->forceFill(['external_source' => 'bycel', 'external_id' => $family . ':11'])->save();

        $user = User::create([
            'username' => 'buyer_' . uniqid(),
            'email' => 'buyer_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);

        return Order::create([
            'users_id' => $user->id,
            'product_variation_id' => $variation->id,
            'quantity' => 1,
            'total_price' => 25.00,
            'recipient_phone_number' => '03123456',
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
        ]);
    }

    /** One run of the job, with the refusal it would retry on swallowed. */
    private function attempt(Order $order): void
    {
        try {
            app(SupplierOrderFulfillment::class)->fulfill(Order::find($order->id));
        } catch (SupplierApiException) {
        }
    }

    public static function refusals(): array
    {
        return [
            'recharge 401' => ['recharge', 'direct_recharge', 401],
            'recharge 429' => ['recharge', 'direct_recharge', 429],
            'voucher 401' => ['voucher', 'buy_voucher', 401],
            'voucher 429' => ['voucher', 'buy_voucher', 429],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_does_not_erase_a_delivery_recorded_during_the_request(string $family, string $path, int $status): void
    {
        $order = $this->order($family);
        $this->answer = $status;
        $this->duringPath = $path;
        $this->during = fn () => app(SupplierOrderFulfillment::class)
            ->recordDelivery(Order::find($order->id), '<ul><li>STAFF-CODE</li></ul>');

        $this->attempt($order);

        $this->assertSame('completed', $order->refresh()->external_status);
        $this->assertStringContainsString('STAFF-CODE', $order->code);

        // Bycel is healthy again and the job has its next try.
        $this->answer = 200;
        $this->attempt($order);

        $this->assertSame(1, $this->purchases, 'the retry bought a product the customer already has');
        $this->assertSame('completed', $order->refresh()->external_status);
    }

    #[DataProvider('refusals')]
    public function test_a_refused_purchase_nobody_touched_is_sent_again(string $family, string $path, int $status): void
    {
        $order = $this->order($family);
        $this->answer = $status;
        $this->attempt($order);

        $this->assertNull($order->refresh()->external_order_id);
        $this->assertNull($order->external_status);

        $this->answer = 200;
        $this->attempt($order);

        $this->assertSame(2, $this->purchases);
        $this->assertNotNull($order->refresh()->external_order_id);
    }

    /** The product list and the report are read first, which takes seconds. */
    public function test_a_delivery_recorded_while_the_purchase_is_prepared_stops_it(): void
    {
        $order = $this->order('recharge');
        $this->duringPath = 'last_pin_report';
        $this->during = fn () => app(SupplierOrderFulfillment::class)->recordDelivery(Order::find($order->id));

        $this->attempt($order);
        $this->attempt($order);

        $this->assertSame(0, $this->purchases);
        $this->assertSame('completed', $order->refresh()->external_status);
        $this->assertSame(0, BycelPurchase::where('order_id', $order->id)->count());
    }

    public function test_a_rejection_while_the_purchase_is_prepared_stops_it(): void
    {
        $order = $this->order('voucher');
        $this->duringPath = 'last_pin_report';
        // The refund itself is the CMS controller's; only the status matters here.
        $this->during = fn () => DB::table('orders')->where('id', $order->id)
            ->update(['statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED]);

        $this->attempt($order);
        $this->attempt($order);

        $this->assertSame(0, $this->purchases, 'a refunded order was bought');
        $this->assertNull($order->refresh()->external_order_id);
    }

    /** The hourly alarm counts from the send, as the Supplier health list does. */
    public function test_an_old_order_parked_a_minute_ago_raises_no_alarm(): void
    {
        config(['services.1xpanel.base_url' => 'https://1xpanel.test', 'services.1xpanel.key' => 'k', 'services.1xpanel.enabled' => true]);
        $order = $this->order('recharge');
        DB::table('orders')->where('id', $order->id)->update([
            'external_source' => '1xpanel', 'external_order_id' => 'parked-x', 'external_order_uuid' => 'x',
            'external_status' => 'pending', 'created_at' => now()->subDays(4), 'supplier_sent_at' => now()->subMinute(),
        ]);
        $alarms = [];
        \Illuminate\Support\Facades\Log::listen(function ($log) use (&$alarms) {
            if (str_contains($log->message, 'parked for over an hour')) {
                $alarms[] = $log->context['order_ids'];
            }
        });

        $this->artisan('1xpanel:check-orders');
        $this->assertSame([], $alarms);

        DB::table('orders')->where('id', $order->id)->update(['supplier_sent_at' => now()->subHours(2)]);
        $this->artisan('1xpanel:check-orders');
        $this->assertSame([[$order->id]], $alarms);
        $this->assertTrue(OrdersNeedingStaff::query('1xpanel')->whereKey($order->id)->exists());
    }
}
