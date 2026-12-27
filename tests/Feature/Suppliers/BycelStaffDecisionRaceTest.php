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
    private string $result = 'OK';
    private array $report = [['MerchantPurchaseId' => 100]];
    private ?string $duringState = null;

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
                    'FinalSellingPrice_LBP' => 1000, 'FacePrice_USD' => 5,
                ]]);
            }
            if (str_contains($path, 'last_pin_report')) {
                return Http::response($this->report);
            }

            $this->purchases++;

            return $this->answer === 200
                ? Http::response([['Result' => $this->result]])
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

    public static function latePolls(): array
    {
        return ['the poll, listed during the request' => [false], 'bycel:reconcile, which reads the order after the refusal' => [true]];
    }

    /** A 401 proves nothing was bought: the order waits for the job's next try, it is not refunded. */
    #[DataProvider('latePolls')]
    public function test_a_poll_that_meets_a_refused_purchase_leaves_the_order_to_the_retry(bool $reconcile): void
    {
        $order = $this->order('recharge');
        $this->answer = 401;
        $this->duringPath = 'direct_recharge';
        $listed = null;
        $this->during = function () use (&$listed, $order) {
            $listed = Order::find($order->id);
        };
        $this->attempt($order);
        $this->assertSame('pending', $listed->external_status);

        app(SupplierOrderFulfillment::class)->refreshStatus($reconcile ? Order::find($order->id) : $listed);

        $order->refresh();
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertNull($order->external_status);
        $this->assertNull($order->external_order_id);
        $this->assertSame(0.0, (float) User::find($order->users_id)->credits_balance);

        $this->answer = 200;
        $this->attempt($order);
        $this->assertSame(2, $this->purchases, 'the retry buys it once');
        $this->assertSame(BycelPurchase::STATE_DELIVERED, BycelPurchase::where('order_id', $order->id)->value('state'));
    }

    /** The late poll judged the first try; the second one, with the same id, is on its way. */
    public function test_a_verdict_on_an_earlier_try_does_not_touch_the_one_in_flight(): void
    {
        $order = $this->order('voucher');
        $this->answer = 401;
        $this->duringPath = 'buy_voucher';
        $listed = null;
        $this->during = function () use (&$listed, $order) {
            $listed = Order::find($order->id);
        };
        $this->attempt($order);

        $this->travel(2)->minutes();
        $this->answer = 200;
        // The purchase was read as refused a moment before the second try re-opened it.
        $connector = \Mockery::mock(app(SupplierRegistry::class)->get('bycel'));
        $connector->shouldReceive('checkOrder')->andReturn(new \App\Services\Suppliers\SupplierOrderResult($listed->external_order_id, 'failed', []));
        $registry = \Mockery::mock(SupplierRegistry::class);
        $registry->shouldReceive('get')->andReturn($connector);
        $this->during = fn () => (new SupplierOrderFulfillment($registry))->refreshStatus($listed);
        $this->attempt($order);

        $order->refresh();
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertSame(0.0, (float) User::find($order->users_id)->credits_balance);
        $this->assertNotSame('failed', $order->external_status);
    }

    /** The refusal is written in one go: a poll between two writes saw a dead purchase still held. */
    public function test_a_refused_purchase_and_its_order_are_released_together(): void
    {
        $order = $this->order('recharge');
        $this->answer = 401;
        $levels = [];
        DB::listen(function ($query) use (&$levels) {
            if (preg_match('~^update .(bycel_purchases|orders). set .*(state|external_order_id)~', $query->sql)
                && (in_array('failed', $query->bindings, true) || str_contains($query->sql, '`external_order_id` = ? and'))) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->attempt($order);

        $this->assertNotEmpty($levels);
        // The test itself is one transaction, so inside another means level 2.
        $this->assertSame([2], array_values(array_unique($levels)));
    }

    /** A row can show up before the reply. Called ambiguous, it was offered for a refund mid-purchase. */
    public function test_a_poll_does_not_judge_a_purchase_whose_request_is_still_open(): void
    {
        $order = $this->order('voucher');
        $this->duringPath = 'buy_voucher';
        $this->report = [['MerchantPurchaseId' => 100]];
        $this->during = function () use ($order) {
            $this->report = [
                ['MerchantPurchaseId' => 101, 'Qty' => 1, 'PinCode' => 'P', 'DirectRecharge' => '', 'FinalSellingPrice_LBP' => 1000, 'FacePrice_USD' => 5],
                ['MerchantPurchaseId' => 100],
            ];
            app(SupplierOrderFulfillment::class)->refreshStatus(Order::find($order->id));
            $this->duringState = BycelPurchase::where('order_id', $order->id)->value('state');
        };

        $this->attempt($order);

        $this->assertSame(BycelPurchase::STATE_SENT, $this->duringState);
        // Once the request is over the row is judged as before: one match proves nothing.
        $this->assertSame(BycelPurchase::STATE_AMBIGUOUS, BycelPurchase::where('order_id', $order->id)->value('state'));
    }

    public function test_reconcile_counts_from_the_last_try(): void
    {
        $order = $this->order('voucher');
        $this->attempt($order);
        DB::table('bycel_purchases')->where('order_id', $order->id)->update(['state' => 'sent', 'created_at' => now()->subHours(2)]);
        $ledger = app(BycelPurchaseLedger::class);

        $this->assertCount(0, $ledger->findOpenOlderThan(15));

        DB::table('bycel_purchases')->where('order_id', $order->id)->update(['request_at' => now()->subMinutes(20)]);
        $this->assertCount(1, $ledger->findOpenOlderThan(15));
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

    public static function newerOutcomes(): array
    {
        return [
            'refused and refunded' => [200, 'ERR', 'failed', 'bycel_error', Order::STATUS_REJECTED, 25.0],
            'outcome unknown' => [500, 'OK', 'pending', 'bycel_indeterminate', Order::STATUS_APPROVED, 0.0],
        ];
    }

    /** The poll read the purchase while its request was open, and writes after the job is done. */
    #[DataProvider('newerOutcomes')]
    public function test_a_late_poll_does_not_erase_a_newer_outcome(int $answer, string $result, string $status, string $reason, int $orderStatus, float $balance): void
    {
        $order = $this->order('recharge');
        [$this->answer, $this->result] = [$answer, $result];
        $this->duringPath = 'direct_recharge';
        $listed = $late = null;
        $bycel = app(SupplierRegistry::class)->get('bycel');
        $this->during = function () use (&$listed, &$late, $order, $bycel) {
            $listed = Order::find($order->id);
            $late = $bycel->checkOrder($listed);
        };
        $this->attempt($order);
        $this->assertSame('pending', $late->status);

        $connector = \Mockery::mock($bycel);
        $connector->shouldReceive('checkOrder')->andReturn($late);
        $registry = \Mockery::mock(SupplierRegistry::class);
        $registry->shouldReceive('get')->andReturn($connector);
        (new SupplierOrderFulfillment($registry))->refreshStatus($listed);

        $order->refresh();
        $this->assertSame($status, $order->external_status);
        $this->assertArrayHasKey($reason, (array) $order->external_response);
        $this->assertSame($orderStatus, (int) $order->statuses_id);
        $this->assertSame($balance, (float) User::find($order->users_id)->credits_balance);
    }
}
