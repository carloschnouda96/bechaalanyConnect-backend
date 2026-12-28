<?php

namespace Tests\Unit;

use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\Connectors\TopupappConnector;
use App\Services\Suppliers\LowBalanceAlert;
use App\Services\Suppliers\SupplierApiException;
use App\Services\Suppliers\SupplierOrderResult;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Topupapp\TopupappRateLimitedException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Top Up: every request is faked and stray requests are refused, so a test can never reach
 * topupapp.net. The API reference is behind a login, so the payload shapes here are the ones
 * from the brief.
 */
class TopupappConnectorTest extends TestCase
{
    use CreatesCatalog;

    private const BASE = 'https://topupapp.test/api/v2/b2b';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.topupapp.base_url' => self::BASE,
            'services.topupapp.token' => 'secret-token-123',
            'services.topupapp.enabled' => true,
            'services.topupapp.vouchers_enabled' => false,
            'services.topupapp.phone_format' => 'national8',
            'services.topupapp.price_tolerance_pct' => 2,
        ]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function connector(): TopupappConnector
    {
        return app(TopupappConnector::class);
    }

    /** Stored, as it always is by now: the connector reads it again right before it buys. */
    private function order(array $attrs = []): Order
    {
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

        $order = new Order();
        $order->users_id = $user->id;
        $order->product_variation_id = $this->createVariation(9.99, Product::TYPE_PHONE)->id;
        $order->statuses_id = Order::STATUS_APPROVED;
        $order->credits_applied_status = Order::STATUS_APPROVED;
        $order->quantity = 1;
        $order->total_price = 9.99;
        $order->external_order_uuid = 'uuid-topup-1';
        $order->recipient_phone_number = '03 123 456';
        foreach ($attrs as $k => $v) {
            $order->{$k} = $v;
        }
        // The uuid is unique and asserted on, so a test's next order takes it over.
        Order::where('external_order_uuid', $order->external_order_uuid)->forceDelete();
        $order->save();

        return $order;
    }

    private function variation(int $type = Product::TYPE_PHONE, string $externalType = 'direct_recharge', float $cost = 5.00): ProductsVariation
    {
        $product = new Product();
        $product->external_source = TopupappConnector::KEY;
        $product->external_id = '501';
        $product->product_type_id = $type;

        $variation = new ProductsVariation();
        $variation->external_id = '501';
        $variation->product_type_id = $type;
        $variation->external_type = $externalType;
        $variation->cost_price = $cost;
        $variation->external_qty_values = ['min' => 1, 'max' => 1];
        $variation->setRelation('product', $product);

        return $variation;
    }

    private function livePreview(float $price = 5.00, bool $direct = true): array
    {
        return ['data' => ['id' => 501, 'price' => $price, 'currency' => ['code' => 'USD'],
            'direct_recharge' => ['supported' => $direct, 'enabled' => $direct]]];
    }

    // ---------------------------------------------------------------- catalog

    public function test_catalog_maps_modes_and_skips_what_it_cannot_sell(): void
    {
        Http::fake([
            self::BASE . '/categories*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'Telecom', 'subcategories' => [['id' => 10, 'name' => 'Alfa']]],
                ['id' => 2, 'name' => 'Gaming'],
            ]]),
            self::BASE . '/products*' => function (Request $r) {
                if (str_contains($r->url(), 'subcategory_id=10')) {
                    return Http::response(['data' => [
                        ['id' => 501, 'name' => 'Alfa $5', 'price' => 5.0, 'currency' => ['code' => 'USD'],
                            'can_direct_recharge' => true, 'direct_recharge' => ['supported' => true, 'enabled' => true]],
                        ['id' => 502, 'name' => 'Alfa LBP', 'price' => 500000, 'currency' => ['code' => 'LBP'],
                            'can_direct_recharge' => true, 'direct_recharge' => ['supported' => true, 'enabled' => true]],
                        ['id' => 503, 'name' => 'Phone only', 'price' => 3.0, 'required_fields' => ['phone_number']],
                    ], 'meta' => ['last_page' => 1]]);
                }

                return Http::response(['data' => [
                    ['id' => 601, 'name' => 'PUBG 60', 'price' => 1.2, 'required_fields' => ['player_id']],
                    ['id' => 602, 'name' => 'Two inputs', 'price' => 1.0, 'required_fields' => ['player_id', 'server']],
                    ['id' => 603, 'name' => 'Voucher', 'price' => 2.0],
                    ['id' => 604, 'name' => 'Free', 'price' => 0, 'required_fields' => ['player_id']],
                ]]);
            },
        ]);

        $byId = collect($this->connector()->fetchCatalog())->keyBy('externalId');

        $this->assertEqualsCanonicalizing(['501', '503', '601', '604'], $byId->keys()->all());
        $this->assertSame(Product::TYPE_PHONE, $byId['501']->productTypeId);
        $this->assertSame('sub:10', $byId['501']->categoryExternalId);
        $this->assertSame('Telecom › Alfa', $byId['501']->categoryName);
        $this->assertSame(['min' => 1, 'max' => 1], $byId['501']->qtyValues);
        $this->assertSame('required_phone', $byId['503']->externalType);
        $this->assertSame(Product::TYPE_USER_ID, $byId['601']->productTypeId);
        $this->assertSame('cat:2', $byId['601']->categoryExternalId);
        $this->assertFalse($byId['604']->available, 'a $0 price is never offered');
    }

    public function test_vouchers_import_only_when_switched_on(): void
    {
        Http::fake([
            self::BASE . '/categories*' => Http::response(['data' => [['id' => 2, 'name' => 'Cards']]]),
            self::BASE . '/products*' => Http::response(['data' => [['id' => 603, 'name' => 'Voucher', 'price' => 2.0]]]),
        ]);

        $this->assertSame([], $this->connector()->fetchCatalog());

        config(['services.topupapp.vouchers_enabled' => true]);
        $row = $this->connector()->fetchCatalog()[0];
        $this->assertSame(Product::TYPE_CODE, $row->productTypeId);
    }

    public function test_a_failing_page_aborts_the_whole_catalog_instead_of_returning_part_of_it(): void
    {
        Http::fake([
            self::BASE . '/categories*' => Http::response(['data' => [['id' => 2, 'name' => 'Cards']]]),
            self::BASE . '/products*' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->expectException(SupplierApiException::class);
        $this->connector()->fetchCatalog();
    }

    // ----------------------------------------------------------------- orders

    public function test_a_direct_recharge_sends_the_documented_body_and_never_customer_details(): void
    {
        Http::fake([
            self::BASE . '/products/501' => Http::response($this->livePreview()),
            self::BASE . '/orders' => Http::response(['data' => ['id' => 9001, 'status' => 'pending', 'order_number' => 'T-1']], 201),
        ]);

        $result = $this->connector()->placeOrder($this->order(), $this->variation());

        $this->assertSame('9001', $result->externalOrderId);
        $this->assertSame(SupplierOrderResult::PENDING, $result->status);

        Http::assertSent(function (Request $r) {
            if ($r->method() !== 'POST') {
                return true;
            }
            $b = $r->data();

            return $r->hasHeader('X-Currency', 'USD')
                && $r->hasHeader('Authorization', 'Bearer secret-token-123')
                && $b['type'] === 'cartless'
                && $b['product_id'] === 501
                && $b['reference'] === 'uuid-topup-1'
                && $b['direct_recharge'] === true
                && $b['direct_recharge_phone_number'] === '03123456'
                && !isset($b['customer_email']) && !isset($b['customer_phone']) && !isset($b['price']);
        });
    }

    public function test_when_direct_recharge_is_gone_the_live_product_decides_the_fallback_field(): void
    {
        Http::fake([
            self::BASE . '/products/501' => Http::response($this->livePreview(5.0, direct: false)),
            self::BASE . '/orders' => Http::response(['data' => ['id' => 9002, 'status' => 'pending']], 201),
        ]);

        $this->connector()->placeOrder($this->order(), $this->variation());

        Http::assertSent(fn (Request $r) => $r->method() !== 'POST'
            || ($r->data()['required_fields'] === ['phone_number' => '03123456'] && !isset($r->data()['direct_recharge'])));
    }

    public function test_an_id_product_sends_its_required_field(): void
    {
        Http::fake([
            self::BASE . '/products/501' => Http::response(['data' => ['id' => 501, 'price' => 5.0]]),
            self::BASE . '/orders' => Http::response(['data' => ['id' => 9003, 'status' => 'pending']], 201),
        ]);

        $this->connector()->placeOrder(
            $this->order(['recipient_user' => ' 55512 ']),
            $this->variation(Product::TYPE_USER_ID, 'required:player_id')
        );

        Http::assertSent(fn (Request $r) => $r->method() !== 'POST' || $r->data()['required_fields'] === ['player_id' => '55512']);
    }

    public function test_a_price_rise_fails_the_order_before_anything_is_posted(): void
    {
        Http::fake([self::BASE . '/products/501' => Http::response($this->livePreview(5.50))]);

        $result = $this->connector()->placeOrder($this->order(), $this->variation());

        $this->assertSame(SupplierOrderResult::FAILED, $result->status);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_bad_input_and_quantity_fail_without_any_request(): void
    {
        Http::fake();

        $badPhone = $this->connector()->placeOrder($this->order(['recipient_phone_number' => 'abc']), $this->variation());
        $twoUnits = $this->connector()->placeOrder($this->order(['quantity' => 2]), $this->variation());

        $this->assertSame(SupplierOrderResult::FAILED, $badPhone->status);
        $this->assertSame(SupplierOrderResult::FAILED, $twoUnits->status);
        Http::assertNothingSent();
    }

    public function test_a_timeout_or_server_error_parks_the_order_and_is_never_a_failure(): void
    {
        Log::spy();

        foreach ([500, 408, 409] as $status) {
            Http::fake([
                self::BASE . '/products/501' => Http::response($this->livePreview()),
                self::BASE . '/orders' => Http::response(['message' => 'x'], $status),
            ]);

            $result = $this->connector()->placeOrder($this->order(), $this->variation());

            $this->assertSame(SupplierOrderResult::PENDING, $result->status, "HTTP {$status}");
            $this->assertSame('parked-uuid-topup-1', $result->externalOrderId);
        }
    }

    public function test_a_created_answer_without_an_id_is_parked_not_trusted(): void
    {
        Http::fake([
            self::BASE . '/products/501' => Http::response($this->livePreview()),
            self::BASE . '/orders' => Http::response(['data' => ['status' => 'pending']], 201),
        ]);

        $this->assertStringStartsWith('parked-', $this->connector()->placeOrder($this->order(), $this->variation())->externalOrderId);
    }

    public function test_auth_ip_and_wallet_problems_are_retryable_and_never_refund(): void
    {
        foreach ([[401, 'x'], [403, 'x'], [402, 'x'], [422, 'Insufficient wallet balance']] as [$status, $message]) {
            Http::fake([
                self::BASE . '/products/501' => Http::response($this->livePreview()),
                self::BASE . '/orders' => Http::response(['message' => $message], $status),
            ]);

            try {
                $this->connector()->placeOrder($this->order(), $this->variation());
                $this->fail("HTTP {$status} must throw so the job retries");
            } catch (SupplierApiException $e) {
                $this->assertStringNotContainsString('secret-token-123', $e->getMessage());
            }
        }
    }

    public function test_a_definite_refusal_is_a_failed_order(): void
    {
        Http::fake([
            self::BASE . '/products/501' => Http::response($this->livePreview()),
            self::BASE . '/orders' => Http::response(['message' => 'Invalid phone number'], 422),
        ]);

        $result = $this->connector()->placeOrder($this->order(), $this->variation());

        $this->assertSame(SupplierOrderResult::FAILED, $result->status);
        $this->assertSame(422, $result->raw['http_status']);
    }

    public function test_a_rate_limit_backs_off_every_later_call_without_http(): void
    {
        Http::fake([self::BASE . '/balance' => Http::response([], 429, ['Retry-After' => '30'])]);

        $this->assertNull($this->connector()->balance(), 'reads fail soft');

        Http::fake();
        try {
            app(\App\Services\Topupapp\TopupappClient::class)->order('1');
            $this->fail('must back off');
        } catch (TopupappRateLimitedException) {
        }
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ polling

    public function test_polling_maps_statuses_and_keeps_the_audit_fields(): void
    {
        $order = $this->order(['external_order_id' => '9001', 'external_status' => 'pending']);
        $order->setRelation('product_variation', $this->variation());

        Http::fake([self::BASE . '/orders/9001' => Http::sequence()
            ->push(['data' => ['id' => 9001, 'status' => 'pending']])
            ->push(['data' => ['id' => 9001, 'status' => 'completed', 'order_number' => 'T-1', 'final_amount' => 4.8,
                'direct_recharge' => ['provider_response' => ['status_code' => 200, 'message' => 'ok']]]])
            ->push(['data' => ['id' => 9001, 'status' => 'failed']])
            ->push(['data' => ['id' => 9001, 'status' => 'mystery']]),
        ]);

        $c = $this->connector();
        $this->assertSame('pending', $c->checkOrder($order)->status);

        $done = $c->checkOrder($order);
        $this->assertSame('completed', $done->status);
        $this->assertSame('T-1', $done->raw['order_number']);
        $this->assertSame(200, $done->raw['provider_response']['status_code']);

        $this->assertSame('failed', $c->checkOrder($order)->status);
        $this->assertSame('pending', $c->checkOrder($order)->status, 'an unknown status keeps the stored one');
    }

    public function test_a_parked_order_is_echoed_without_a_request(): void
    {
        Http::fake();
        $order = $this->order(['external_order_id' => 'parked-abc', 'external_status' => 'pending']);

        $this->assertSame('parked-abc', $this->connector()->checkOrder($order)->externalOrderId);
        Http::assertNothingSent();
    }

    public function test_a_voucher_completes_only_with_a_readable_code(): void
    {
        $order = $this->order(['external_order_id' => '9001', 'external_status' => 'pending']);
        $order->setRelation('product_variation', $this->variation(Product::TYPE_CODE, 'voucher'));

        Http::fake([self::BASE . '/orders/9001' => Http::sequence()
            ->push(['data' => ['id' => 9001, 'status' => 'completed']])
            ->push(['data' => ['id' => 9001, 'status' => 'completed', 'codes' => ['AB<1>', ['code' => 'CD2']]]]),
        ]);

        $empty = $this->connector()->checkOrder($order);
        $this->assertSame('pending', $empty->status);
        $this->assertTrue($empty->raw['topupapp_needs_review']);

        $full = $this->connector()->checkOrder($order);
        $this->assertSame('completed', $full->status);
        $this->assertSame('<ul><li>AB&lt;1&gt;</li><li>CD2</li></ul>', $order->code);
    }

    // ------------------------------------------------------------------- wallet

    public function test_balance_reads_the_usd_wallet_and_the_credit_limit_only(): void
    {
        Http::fake([self::BASE . '/balance' => Http::response(['currency' => 'LBP', 'balance' => 9000000,
            'wallets' => [['currency' => 'LBP', 'balance' => 9000000], ['currency' => 'USD', 'balance' => 42.5, 'credit_limit' => 100, 'available_balance' => 142.5]]])]);

        $this->assertSame(42.5, $this->connector()->balance());
        $this->assertSame(100.0, $this->connector()->creditLine());
    }

    public function test_a_non_usd_only_account_shows_no_balance(): void
    {
        Http::fake([self::BASE . '/balance' => Http::response(['currency' => 'LBP', 'balance' => 9000000])]);

        $this->assertNull($this->connector()->balance());
    }

    public function test_the_low_balance_alert_fires_once_an_hour_and_counts_the_credit_line(): void
    {
        Log::spy();
        config(['services.topupapp.low_balance_usd' => 50]);
        Http::fake([self::BASE . '/balance' => Http::sequence()
            ->push(['currency' => 'USD', 'balance' => 20, 'credit_limit' => 10])   // balance read
            ->push(['currency' => 'USD', 'balance' => 20, 'credit_limit' => 10])   // credit line read
            ->push(['currency' => 'USD', 'balance' => 20, 'credit_limit' => 10])
            ->push(['currency' => 'USD', 'balance' => 45, 'credit_limit' => 10])
            ->push(['currency' => 'USD', 'balance' => 45, 'credit_limit' => 10])]);

        $this->assertTrue(LowBalanceAlert::check($this->connector()));
        $this->assertTrue(LowBalanceAlert::check($this->connector()));
        Log::shouldHaveReceived('critical')->with('Supplier wallet below threshold', \Mockery::any())->once();

        Cache::flush();
        $this->assertFalse(LowBalanceAlert::check($this->connector()), '45 + 10 is above 50');
    }

    public function test_it_is_registered_and_off_until_enabled(): void
    {
        $this->assertInstanceOf(TopupappConnector::class, app(SupplierRegistry::class)->get('topupapp'));

        config(['services.topupapp.enabled' => false]);
        $this->assertFalse($this->connector()->isEnabled());
    }
}
