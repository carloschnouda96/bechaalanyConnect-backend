<?php

namespace Tests\Feature\Suppliers;

use App\ApiKey;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\SupplierOrderFulfillment;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * A supplier's switch (`*_SYNC_ENABLED`) is its master switch. Off means nothing is bought from
 * it and nothing new is sold for it, while the orders it already holds are still followed to
 * the end and stay visible to staff (QA SUP-F08).
 */
class SupplierSwitchedOffTest extends TestCase
{
    use CreatesCatalog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.swift.base_url' => 'https://swift.test', 'services.swift.key' => 'k', 'services.swift.enabled' => false]);
    }

    private function user(float $balance = 0): User
    {
        return User::create([
            'username' => 'off_' . uniqid(), 'email' => 'off_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1, 'credits_balance' => $balance,
            'total_purchases' => 0, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function swiftVariation(): ProductsVariation
    {
        $variation = $this->createVariation(10.00, Product::TYPE_USER_ID);
        $variation->forceFill(['external_source' => 'swift', 'external_id' => '1', 'cost_price' => 5])->save();
        $variation->product->forceFill(['external_source' => 'swift', 'external_id' => '1'])->save();

        return $variation->refresh();
    }

    private function order(array $extra = []): Order
    {
        return Order::create($extra + [
            'users_id' => $this->user()->id, 'product_variation_id' => $this->swiftVariation()->id, 'quantity' => 1,
            'total_price' => 10, 'recipient_user' => '+9613123456',
            'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
        ])->fresh();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Off Admin';
        $admin->email = 'off_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function health(): string
    {
        return $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/supplier-health')->assertOk()->getContent();
    }

    public function test_the_storefront_refuses_a_product_of_a_switched_off_supplier_before_charging(): void
    {
        Queue::fake();
        $user = $this->user(50);
        Sanctum::actingAs($user);

        $this->postJson('/api/en/save-order', ['product_variation_id' => $this->swiftVariation()->id, 'quantity' => 1, 'recipient_user' => '+9613123456'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'product_unavailable');

        $this->assertEquals(50.0, (float) $user->fresh()->credits_balance);
        $this->assertSame(0, Order::where('users_id', $user->id)->count());
    }

    public function test_the_reseller_api_refuses_it_too(): void
    {
        Queue::fake();
        $user = $this->user(50);
        $user->forceFill(['api_enabled' => 1])->save();
        [, $key] = ApiKey::issue($user, 'test');

        $this->withHeader('Authorization', 'Bearer ' . $key)->postJson('/api/v1/orders', [
            'variation_id' => $this->swiftVariation()->id, 'quantity' => 1, 'client_order_id' => 'OFF-1', 'recipient_user' => '+9613123456',
        ])->assertStatus(422);

        $this->assertEquals(50.0, (float) $user->fresh()->credits_balance);
    }

    public function test_the_same_product_sells_again_once_the_supplier_is_switched_on(): void
    {
        Queue::fake();
        config(['services.swift.enabled' => true]);
        $user = $this->user(50);
        Sanctum::actingAs($user);

        $this->postJson('/api/en/save-order', ['product_variation_id' => $this->swiftVariation()->id, 'quantity' => 1, 'recipient_user' => '+9613123456'])
            ->assertStatus(201);
    }

    public function test_an_approved_order_is_not_bought_and_staff_can_see_it(): void
    {
        Http::fake(['*' => Http::response(['order' => 77])]);
        $order = $this->order();
        $criticals = [];
        Log::listen(function ($m) use (&$criticals) {
            if ($m->level === 'critical') {
                $criticals[] = $m->message;
            }
        });

        app(SupplierOrderFulfillment::class)->fulfill($order);

        Http::assertNothingSent();
        $this->assertNull($order->fresh()->external_order_id);
        $this->assertNotEmpty(array_filter($criticals, fn ($m) => str_contains($m, 'switched off')), 'a paid order was left unsent and nobody is told');
        $this->assertStringContainsString('supplier-health/retry/' . $order->id, $this->health());
    }

    /** The job would refuse it, so "queued for fulfillment" told staff the order was on its way. */
    public function test_retry_says_the_supplier_is_switched_off_and_queues_nothing(): void
    {
        Queue::fake();
        $order = $this->order();
        $retry = fn () => $this->actingAs($this->admin(), 'admin')->put('/admin/supplier-health/retry/' . $order->id);

        $this->assertStringContainsString('switched off', (string) $retry()->assertRedirect()->getSession()->get('success'));
        Queue::assertNothingPushed();

        config(['services.swift.enabled' => true]);
        $this->assertStringContainsString('queued', (string) $retry()->assertRedirect()->getSession()->get('success'));
        Queue::assertPushed(\App\Jobs\FulfillSupplierOrderJob::class, 1);
    }

    public function test_orders_it_already_holds_are_still_polled(): void
    {
        Http::fake(['*' => Http::response(['status' => 'Completed'])]);
        $order = $this->order(['external_source' => 'swift', 'external_order_id' => '9001', 'external_status' => 'pending']);

        Artisan::call('swift:check-orders');

        $this->assertSame('completed', $order->fresh()->external_status, 'a pending order of a switched-off supplier was never followed up');
    }

    public function test_a_switched_off_supplier_with_no_open_orders_is_not_called(): void
    {
        Http::fake();

        Artisan::call('swift:check-orders');

        Http::assertNothingSent();
    }

    public function test_supplier_health_still_shows_a_switched_off_supplier_that_holds_orders(): void
    {
        Http::fake(['*' => Http::response(['balance' => '12.5', 'currency' => 'USD'])]);
        $this->order(['external_source' => 'swift', 'external_order_id' => '9001', 'external_status' => 'pending']);

        $html = $this->health();

        $this->assertStringContainsString('swift', $html);
        $this->assertStringContainsString('Switched off', $html);
    }

    public function test_the_http_cron_polls_a_switched_off_supplier_that_holds_orders(): void
    {
        config(['services.cron.token' => 'test-cron-token']);
        Http::fake(['*' => Http::response(['status' => 'Completed'])]);
        $order = $this->order(['external_source' => 'swift', 'external_order_id' => '9001', 'external_status' => 'pending']);

        $this->withHeader('X-Cron-Token', 'test-cron-token')->getJson('/api/cron/suppliers/check-orders')
            ->assertOk()
            ->assertJsonFragment(['suppliers' => ['swift']]);

        $this->assertSame('completed', $order->fresh()->external_status);
    }
}
