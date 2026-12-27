<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Order;
use App\Product;
use App\Services\Suppliers\SupplierApiException;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierRegistry;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Staff reject an order, or mark it delivered, while the job is getting its purchase ready.
 * Nothing has been sent yet, so nothing may be: the customer was refunded and supplied anyway,
 * or the shop bought the item a second time (VER3-001).
 */
class StaffDecisionBeforeSendTest extends TestCase
{
    use CreatesCatalog;

    private const CONFIG = [
        'swift' => ['base_url' => 'https://swift.test', 'key' => 'k'],
        '1xpanel' => ['base_url' => 'https://panel.test', 'key' => 'k'],
        'yassen' => ['base_url' => 'https://yassen.test', 'token' => 'k'],
        'usharez' => ['base_url' => 'https://usharez.test', 'token' => 'k', 'lbp_per_usd' => 89500, 'quota_async' => true],
        'umanage' => ['base_url' => 'https://umanage.test', 'key' => 'k', 'secret' => 'k', 'store_id' => null, 'lbp_per_usd' => 89500],
        'topupapp' => ['base_url' => 'https://topupapp.test/api', 'token' => 'k'],
    ];

    private int $purchases = 0;

    /** Run once, while the first request whose address contains $duringPath is open. */
    private ?\Closure $during = null;
    private string $duringPath = '';

    private function order(string $key, string $externalId, int $type): Order
    {
        foreach (self::CONFIG[$key] + ['enabled' => true] as $name => $value) {
            config(["services.{$key}.{$name}" => $value]);
        }
        Cache::flush();
        $this->app->forgetInstance(SupplierRegistry::class);

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->during && str_contains($request->url(), $this->duringPath)) {
                [$run, $this->during] = [$this->during, null];
                $run();
            }
            if (str_contains($request->url(), '/stores') && $request->method() === 'GET') {
                return Http::response(['success' => true, 'stores' => [['store_id' => 24]]]);
            }
            if (str_contains($request->url(), '/products/') && $request->method() === 'GET') {
                return Http::response(['data' => ['id' => 4001, 'price' => 5, 'required_fields' => ['player_id']]]);
            }
            $this->purchases++;

            return Http::response([
                'success' => true, 'status' => 'pending', 'order' => str_contains($request->url(), 'umanage') ? ['order_id' => 9, 'status' => 'pending'] : 9,
                'id' => 9, 'order_id' => 9, 'jobId' => 'job-9',
            ]);
        });

        $variation = $this->createVariation(10.00, $type);
        $variation->forceFill(['external_source' => $key, 'external_id' => $externalId, 'cost_price' => 5, 'external_price' => 5])->save();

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
            'total_price' => 10.00,
            'recipient_phone_number' => $type === Product::TYPE_PHONE ? '03123456' : null,
            'recipient_user' => $type === Product::TYPE_USER_ID ? 'player-1' : null,
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
            'external_source' => $key,
        ]);
    }

    private function staff(string $decision, Order $order): void
    {
        $admin = new Admin();
        $admin->name = 'Super';
        $admin->email = 'super_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();
        $this->actingAs($admin->refresh(), 'admin');

        match ($decision) {
            'reject' => $this->put('/admin/orders/bulk-status', ['ids' => (string) $order->id, 'statuses_id' => Order::STATUS_REJECTED, 'notify_customer' => 0]),
            'approve' => $this->put('/admin/orders/bulk-status', ['ids' => (string) $order->id, 'statuses_id' => Order::STATUS_APPROVED, 'notify_customer' => 0]),
            'deliver' => $this->put("/admin/supplier-health/orders/{$order->id}/mark-delivered", ['notify_customer' => 0, 'reason' => 'by hand']),
        };
    }

    /** One run of the job, with the exception it would retry on swallowed. */
    private function attempt(Order $order): void
    {
        try {
            app(SupplierOrderFulfillment::class)->fulfill(Order::find($order->id));
        } catch (SupplierApiException) {
        }
    }

    private function assertDecided(string $decision, Order $order): void
    {
        $order->refresh();
        $this->assertSame(0, $this->purchases, 'a purchase was sent for an order staff had already settled');
        $this->assertSame($decision === 'reject' ? Order::STATUS_REJECTED : Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertSame($decision === 'reject' ? 10.0 : 0.0, (float) User::find($order->users_id)->credits_balance);
        if ($decision === 'deliver') {
            $this->assertSame('completed', $order->external_status);
        }
    }

    public static function reads(): array
    {
        $rows = [];
        foreach (['reject', 'deliver'] as $decision) {
            $rows["topupapp reads the live product, {$decision}"] = ['topupapp', '4001', Product::TYPE_USER_ID, '/products/', $decision];
            $rows["umanage reads its stores, {$decision}"] = ['umanage', 'bundle:5', Product::TYPE_PHONE, '/stores', $decision];
        }

        return $rows;
    }

    #[DataProvider('reads')]
    public function test_a_decision_during_the_read_before_the_purchase_sends_nothing(string $key, string $externalId, int $type, string $path, string $decision): void
    {
        $order = $this->order($key, $externalId, $type);
        $this->duringPath = $path;
        $this->during = fn () => $this->staff($decision, $order);

        $this->attempt($order);
        $this->assertNull($this->during, 'the supplier was never read');
        $this->attempt($order);

        $this->assertDecided($decision, $order);
    }

    public static function untouched(): array
    {
        return [
            'topupapp' => ['topupapp', '4001', Product::TYPE_USER_ID],
            'umanage' => ['umanage', 'bundle:5', Product::TYPE_PHONE],
            'swift' => ['swift', '77', Product::TYPE_USER_ID],
            '1xpanel' => ['1xpanel', '77', Product::TYPE_USER_ID],
            'yassen' => ['yassen', '77', Product::TYPE_USER_ID],
            'usharez' => ['usharez', 'quota:11', Product::TYPE_PHONE],
        ];
    }

    #[DataProvider('untouched')]
    public function test_an_order_nobody_touched_is_bought_once(string $key, string $externalId, int $type): void
    {
        $order = $this->order($key, $externalId, $type);

        $this->attempt($order);
        $this->attempt($order);

        $this->assertSame(1, $this->purchases);
        $this->assertStringContainsString('9', (string) $order->refresh()->external_order_id);
        $this->assertSame('pending', $order->external_status);
    }

    public static function gaps(): array
    {
        $rows = [];
        foreach (['reject', 'deliver'] as $decision) {
            $rows["swift, {$decision}"] = ['swift', '77', Product::TYPE_USER_ID, $decision];
            $rows["1xpanel, {$decision}"] = ['1xpanel', '77', Product::TYPE_USER_ID, $decision];
            $rows["yassen, {$decision}"] = ['yassen', '77', Product::TYPE_USER_ID, $decision];
            $rows["usharez, {$decision}"] = ['usharez', 'quota:11', Product::TYPE_PHONE, $decision];
        }

        return $rows;
    }

    /** The order was checked, then written with no condition: a decision in between was lost. */
    #[DataProvider('gaps')]
    public function test_a_decision_between_the_check_and_the_write_sends_nothing(string $key, string $externalId, int $type, string $decision): void
    {
        $order = $this->order($key, $externalId, $type);
        $done = false;
        DB::listen(function ($query) use (&$done, $order, $decision) {
            if (!$done && preg_match('~^select .id., .statuses_id., .external_order_id., .external_status. from .orders.~', $query->sql)) {
                $done = true;
                $this->staff($decision, $order);
            }
        });

        $this->attempt($order);

        $this->assertTrue($done, 'the check was not seen');
        $this->assertDecided($decision, $order);
        $this->assertNull($order->external_order_id, 'nothing was sent, so nothing may look as if it was');
    }

    /** A rejection taken back means the customer paid again and is still waiting. */
    public function test_rejected_during_the_read_and_approved_again_is_bought_once(): void
    {
        $order = $this->order('topupapp', '4001', Product::TYPE_USER_ID);
        User::whereKey($order->users_id)->update(['credits_balance' => 50]);
        $this->duringPath = '/products/';
        $this->during = fn () => $this->staff('reject', $order);
        $this->attempt($order);
        $this->assertSame(0, $this->purchases);

        $this->staff('approve', $order);
        $this->attempt($order);
        $this->attempt($order);

        $this->assertSame(1, $this->purchases);
        $this->assertSame(50.0, (float) User::find($order->users_id)->credits_balance);
        $this->assertSame('9', (string) $order->refresh()->external_order_id);
    }

    /** Past the last check it cannot be stopped, but the shop has to learn that it paid. */
    public function test_a_purchase_accepted_after_staff_recorded_the_delivery_is_reported(): void
    {
        $order = $this->order('swift', '77', Product::TYPE_USER_ID);
        $reports = [];
        Log::listen(function ($log) use (&$reports) {
            if ($log->level === 'critical' && str_contains($log->message, 'already recorded as delivered')) {
                $reports[] = $log->context['order_id'] ?? null;
            }
        });
        $this->duringPath = 'swift.test';
        $this->during = fn () => $this->staff('deliver', $order);

        $this->attempt($order);

        $this->assertSame(1, $this->purchases);
        $this->assertSame('completed', $order->refresh()->external_status);
        $this->assertSame([$order->id], $reports);
    }
}
