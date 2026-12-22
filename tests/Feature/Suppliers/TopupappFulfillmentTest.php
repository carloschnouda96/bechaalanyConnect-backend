<?php

namespace Tests\Feature\Suppliers;

use App\CreditLedgerEntry;
use App\Models\User;
use App\Order;
use App\Product;
use App\Services\Suppliers\Connectors\TopupappConnector;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\SupplierCategory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Top Up through the real sync and fulfilment engine, with every HTTP call faked.
 */
class TopupappFulfillmentTest extends TestCase
{
    use CreatesCatalog;

    private const BASE = 'https://topupapp.test/api/v2/b2b';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.topupapp.base_url' => self::BASE,
            'services.topupapp.token' => 'tok',
            'services.topupapp.enabled' => true,
        ]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function catalogFake(): array
    {
        return [
            self::BASE . '/categories*' => Http::response(['data' => [['id' => 1, 'name' => 'Telecom', 'subcategories' => [['id' => 10, 'name' => 'Alfa']]]]]),
            self::BASE . '/products*' => Http::response(['data' => [[
                'id' => 501, 'name' => 'Alfa $5', 'price' => 5.0, 'currency' => ['code' => 'USD'],
                'can_direct_recharge' => true, 'direct_recharge' => ['supported' => true, 'enabled' => true],
            ]]]),
        ];
    }

    public function test_the_sync_discovers_categories_then_imports_the_enabled_one(): void
    {
        Http::fake($this->catalogFake());

        Artisan::call('topupapp:sync');

        $category = SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', 'topupapp')->first();
        $this->assertNotNull($category);
        $this->assertSame('sub:10', $category->external_id);
        $this->assertFalse((bool) $category->import_enabled, 'nothing imports until an admin ticks it');

        $category->forceFill(['import_enabled' => true])->save();
        Artisan::call('topupapp:sync');

        $product = Product::withoutGlobalScope('cms_draft_flag')->where('external_source', 'topupapp')->first();
        $this->assertNotNull($product);
        $this->assertSame(Product::TYPE_PHONE, (int) $product->product_type_id);
        $this->assertEquals(5.0, (float) $product->variations()->first()->cost_price);
    }

    /** @return array{0:Order,1:User} */
    private function order(): array
    {
        $variation = $this->createVariation(9.99, Product::TYPE_PHONE);
        $variation->forceFill([
            'external_source' => 'topupapp', 'external_id' => '501', 'external_type' => 'direct_recharge',
            'cost_price' => 5.0, 'external_qty_values' => ['min' => 1, 'max' => 1],
        ])->save();
        $variation->product->forceFill(['external_source' => 'topupapp', 'external_id' => 'group:x'])->save();

        $user = User::create([
            'username' => 'buyer_' . uniqid(), 'email' => 'buyer_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1,
            'credits_balance' => 0, 'total_purchases' => 0, 'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);

        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $variation->id, 'quantity' => 1,
            'total_price' => 9.99, 'recipient_phone_number' => '03123456',
            'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
        ]);

        return [$order, $user];
    }

    public function test_an_order_is_placed_once_and_polled_to_completion(): void
    {
        [$order] = $this->order();
        Http::fake([
            self::BASE . '/products/501' => Http::response(['data' => ['id' => 501, 'price' => 5.0, 'direct_recharge' => ['supported' => true, 'enabled' => true]]]),
            self::BASE . '/orders' => Http::response(['data' => ['id' => 9001, 'status' => 'pending']], 201),
            self::BASE . '/orders/9001' => Http::response(['data' => ['id' => 9001, 'status' => 'completed', 'final_amount' => 4.9]]),
        ]);

        app(SupplierOrderFulfillment::class)->fulfill($order);
        app(SupplierOrderFulfillment::class)->fulfill($order->fresh());   // a retry must not re-send

        $order->refresh();
        $this->assertSame('9001', $order->external_order_id);
        $this->assertSame('pending', $order->external_status);
        Http::assertSentCount(2); // the preview read and one POST

        app(SupplierOrderFulfillment::class)->refreshStatus($order->fresh());

        $this->assertSame('completed', $order->fresh()->external_status);
        $this->assertEquals(4.9, (float) $order->fresh()->external_response['final_amount']);
    }

    public function test_a_failed_order_refunds_the_customer_exactly_once(): void
    {
        [$order, $user] = $this->order();
        Http::fake([
            self::BASE . '/products/501' => Http::response(['data' => ['id' => 501, 'price' => 5.0, 'direct_recharge' => ['supported' => true, 'enabled' => true]]]),
            self::BASE . '/orders' => Http::response(['message' => 'Invalid phone number'], 422),
        ]);

        $fulfillment = app(SupplierOrderFulfillment::class);
        $fulfillment->fulfill($order);
        $fulfillment->fulfill($order->fresh());

        $order->refresh();
        $this->assertSame(Order::STATUS_REJECTED, (int) $order->statuses_id);
        $this->assertEquals(9.99, (float) $user->fresh()->credits_balance);
        $this->assertSame(1, CreditLedgerEntry::where('user_id', $user->id)->count());
    }

    public function test_a_timeout_parks_the_order_without_a_refund_or_a_second_post(): void
    {
        [$order, $user] = $this->order();
        Http::fake([
            self::BASE . '/products/501' => Http::response(['data' => ['id' => 501, 'price' => 5.0, 'direct_recharge' => ['supported' => true, 'enabled' => true]]]),
            self::BASE . '/orders' => Http::response(['message' => 'gateway'], 504),
        ]);

        $fulfillment = app(SupplierOrderFulfillment::class);
        $fulfillment->fulfill($order);
        $fulfillment->fulfill($order->fresh());

        $order->refresh();
        $this->assertStringStartsWith('parked-', (string) $order->external_order_id);
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertEquals(0, (float) $user->fresh()->credits_balance);
        Http::assertSentCount(2);
    }

    public function test_a_blocked_ip_leaves_the_order_unplaced_and_unrefunded(): void
    {
        [$order, $user] = $this->order();
        Http::fake([
            self::BASE . '/products/501' => Http::response(['data' => ['id' => 501, 'price' => 5.0, 'direct_recharge' => ['supported' => true, 'enabled' => true]]]),
            self::BASE . '/orders' => Http::response(['message' => 'IP not allowed'], 403),
        ]);

        try {
            app(SupplierOrderFulfillment::class)->fulfill($order);
        } catch (\Throwable) {
        }

        $order->refresh();
        $this->assertNull($order->external_order_id);
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertEquals(0, (float) $user->fresh()->credits_balance);
    }
}
