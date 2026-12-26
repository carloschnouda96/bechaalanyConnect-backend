<?php

namespace Tests\Feature\Suppliers;

use App\ApiKey;
use App\Models\User;
use App\Order;
use App\ProductPriceVariation;
use App\ProductsVariation;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierProduct;
use App\SupplierCategory;
use App\UserType;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Type any amount" credit (Abou Walid / U-Manage): the counter row sits beside the fixed
 * amounts and is charged as the sum of the fixed amounts it is sent as.
 */
class CustomCreditAmountTest extends TestCase
{
    /** Costs in USD, deliberately not linear, like the supplier's. */
    private const COSTS = ['0.5' => 0.8, '1' => 1.2, '1.5' => 1.9, '2' => 2.2, '2.5' => 3.0, '3' => 3.3];

    private const RANGE = ['min' => 0.5, 'max' => 50, 'step' => 0.5, 'chunk' => 3];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // A product is sold only while its supplier is switched on.
        config(['services.umanage.enabled' => true]);
        $this->sync();
        // Sell at cost + $0.10 so a price can never be mistaken for a cost.
        foreach (self::COSTS as $amount => $cost) {
            $this->row((string) $amount)->forceFill(['price' => $cost + 0.1, 'manual_price' => 1])->saveQuietly();
        }
    }

    private function sync(bool $custom = true): void
    {
        $dto = fn (string $id, float $cost, string $type, ?array $inputs) => new SupplierProduct(
            "sms-credit:alfa:{$id}", "Alfa {$id}", 'umanage-sms-credit', 'Credit Top-Ups', null, $cost, true, 3,
            ['min' => 1, 'max' => 1], $type, inputs: $inputs,
        );
        $rows = [];
        foreach (self::COSTS as $amount => $cost) {
            $rows[] = $dto((string) $amount, $cost, 'sms-credit', null);
        }
        if ($custom) {
            $rows[] = $dto('custom', 0.8, 'sms-credit-custom', [
                ['key' => 'amount', 'kind' => 'amount', 'required' => true, 'range' => self::RANGE],
                ['key' => 'recipient_phone_number', 'kind' => 'phone', 'required' => true],
            ]);
        }

        $connector = new FakeMappedConnector('umanage', $rows);
        $sync = new SupplierCatalogSync();
        $sync->sync($connector, true);
        SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', 'umanage')->get()
            ->each(fn ($c) => $c->forceFill(['import_enabled' => true, 'group_as_single_product' => true])->save());
        $summary = $sync->sync($connector);
        $this->assertSame(0, $summary['errors'], json_encode($sync->issues()));
    }

    private function row(string $id): ProductsVariation
    {
        return ProductsVariation::withoutGlobalScope('cms_draft_flag')
            ->where('external_source', 'umanage')->where('external_id', "sms-credit:alfa:{$id}")->firstOrFail();
    }

    private function buyer(array $extra = []): User
    {
        $user = User::create([
            'username' => 'amt_' . uniqid(), 'email' => 'amt_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1, 'credits_balance' => 100,
            'total_purchases' => 0, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill($extra)->save();

        return $user->fresh();
    }

    private function buy(User $user, mixed $amount, array $extra = [])
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/en/save-order', $extra + [
            'product_variation_id' => $this->row('custom')->id,
            'quantity' => 1,
            'recipient_phone_number' => '71 123 456',
            'recipient_fields' => ['amount' => $amount],
        ]);
    }

    public function test_the_charge_is_the_sum_of_the_transfers(): void
    {
        $user = $this->buyer();

        // $5.50 = $3 + $2.50 → 3.40 + 3.10
        $this->buy($user, '5.5')->assertCreated();
        $order = Order::where('users_id', $user->id)->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(6.5, (float) $order->total_price, 0.0001);
        $this->assertEqualsWithDelta(6.3, (float) $order->cost_total, 0.0001);
        $this->assertEqualsWithDelta(93.5, (float) $user->fresh()->credits_balance, 0.0001);
        $this->assertSame('71123456', $order->recipient_phone_number);
        $this->assertSame(['amount' => '5.5', 'recipient_phone_number' => '71123456'], collect($order->recipient_inputs)->pluck('value', 'key')->all());
        $this->artisan('credits:reconcile');
    }

    public function test_amounts_are_priced_across_the_range(): void
    {
        foreach (['0.5' => 0.9, '3' => 3.4, '3.5' => 4.3, '6' => 6.8, '٥٫٥' => 6.5, '5,50' => 6.5, '50' => 16 * 3.4 + 2.3] as $amount => $total) {
            $user = $this->buyer();
            $this->buy($user, (string) $amount)->assertCreated();
            $this->assertEqualsWithDelta($total, (float) Order::where('users_id', $user->id)->value('total_price'), 0.0001, (string) $amount);
        }
    }

    public function test_an_amount_outside_the_rules_is_refused_before_any_charge(): void
    {
        $user = $this->buyer();

        foreach (['0', '0.25', '5.25', '50.5', '1000', '-5', 'abc', '5.555', '1e1'] as $bad) {
            $this->buy($user, $bad)->assertStatus(422)->assertJsonPath('code', 'recipient_invalid');
        }
        $this->buy($user, '')->assertStatus(422)->assertJsonPath('code', 'recipient_field_required');
        $this->buy($user, '5.5', ['quantity' => 2])->assertStatus(422);
        $this->buy($user, '5.5', ['recipient_phone_number' => ''])->assertStatus(422);

        $this->assertSame(0, Order::where('users_id', $user->id)->count());
        $this->assertEquals(100, (float) $user->fresh()->credits_balance);
    }

    public function test_the_customers_own_user_type_price_applies_to_each_transfer(): void
    {
        $type = UserType::create(['slug' => 'amt-' . uniqid()]);
        ProductPriceVariation::create(['products_variations_id' => $this->row('3')->id, 'user_types_id' => $type->id, 'price' => 3.35]);
        $user = $this->buyer(['user_types_id' => $type->id]);

        $this->buy($user, '5.5')->assertCreated();
        $this->assertEqualsWithDelta(3.35 + 3.1, (float) Order::where('users_id', $user->id)->value('total_price'), 0.0001);

        // And the page shows the same figures, to this customer only.
        $prices = $this->pagePrices();
        $this->assertEquals(3.35, $prices['3']);
        $this->app['auth']->forgetGuards();
        $this->assertEquals(3.4, $this->pagePrices()['3']);
    }

    private function pagePrices(): array
    {
        $product = $this->row('custom')->product->load('subcategory.category');

        $variations = $this->getJson("/api/en/categories/{$product->subcategory->category->slug}/{$product->subcategory->slug}/{$product->slug}")
            ->assertOk()->json('product_variations');
        $row = collect($variations)->firstWhere('id', $this->row('custom')->id);
        $this->assertSame('amount', $row['input_fields'][0]['kind']);
        $this->assertArrayNotHasKey('amount_prices', collect($variations)->firstWhere('id', $this->row('1')->id));

        return $row['amount_prices'];
    }

    public function test_hidden_fixed_amounts_still_price_the_counter_but_withdrawn_ones_do_not(): void
    {
        $this->row('3')->forceFill(['is_active' => 0])->saveQuietly();
        $this->buy($this->buyer(), '3')->assertCreated();

        $this->row('2.5')->forceFill(['supplier_status' => 'withdrawn'])->saveQuietly();
        $user = $this->buyer();
        $this->buy($user, '5.5')->assertStatus(422)->assertJsonPath('code', 'product_unavailable');
        $this->buy($user, '3')->assertCreated();
        $this->assertArrayNotHasKey('2.5', $this->pagePrices());
    }

    public function test_switching_the_counter_off_withdraws_only_that_row(): void
    {
        $this->sync(custom: false);

        $this->assertSame('withdrawn', $this->row('custom')->supplier_status);
        $this->assertSame('available', $this->row('3')->supplier_status);
        $this->buy($this->buyer(), '5.5')->assertStatus(422);
    }

    public function test_a_reseller_sees_the_prices_and_can_order_an_amount(): void
    {
        $user = $this->buyer(['api_enabled' => true]);
        $key = ApiKey::issue($user, 'test', null)[1];
        $id = $this->row('custom')->id;

        $quoted = $this->withHeader('Authorization', 'Bearer ' . $key)->getJson("/api/v1/products/{$id}")->assertOk();
        $this->assertStringContainsString('"amount_prices":{"0.5":0.9', $quoted->getContent());
        $this->assertStringNotContainsString('cost_price', $quoted->getContent());

        $order = $this->withHeader('Authorization', 'Bearer ' . $key)->postJson('/api/v1/orders', [
            'variation_id' => $id, 'quantity' => 1, 'recipient_phone_number' => '71123456',
            'recipient_fields' => ['amount' => '5.5'], 'client_order_id' => 'amt-1',
        ])->assertCreated();
        $this->assertStringContainsString('"amount":"5.5"', $order->getContent());
        $this->assertEqualsWithDelta(6.5, (float) Order::where('users_id', $user->id)->value('total_price'), 0.0001);
    }

    public function test_the_cms_shows_a_note_instead_of_price_cells_and_counts_the_real_profit(): void
    {
        $user = $this->buyer();
        $this->buy($user, '5.5')->assertCreated();
        Order::where('users_id', $user->id)->update(['statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED]);

        $prefix = $this->asStaff();
        $custom = $this->row('custom');

        $matrix = $this->get("{$prefix}/price-matrix?q=" . $custom->product->slug)->assertOk()->assertSee('Its price is the sum of the fixed amounts');
        $matrix->assertDontSee('data-id="' . $custom->id . '"', false)->assertSee('data-id="' . $this->row('3')->id . '"', false);
        $this->get("{$prefix}/products/{$custom->product_id}/edit")->assertOk()->assertSee('Its price is the sum of the fixed amounts');
        $this->get("{$prefix}/products-variations/{$custom->id}/edit")->assertOk()->assertSee('Customers type any amount here');
        $this->get("{$prefix}/orders")->assertOk();
        $this->get("{$prefix}/home")->assertOk();

        $profit = (float) \Illuminate\Support\Facades\DB::table('orders')
            ->join('products_variations', 'products_variations.id', '=', 'orders.product_variation_id')
            ->where('orders.users_id', $user->id)
            ->selectRaw("SUM(orders.total_price - (CASE WHEN products_variations.external_type = 'sms-credit-custom' THEN orders.cost_total ELSE 0 END)) p")->value('p');
        $this->assertEqualsWithDelta(0.2, $profit, 0.0001);
    }

    private function asStaff(): string
    {
        $admin = new Admin();
        $admin->forceFill(['name' => 'Amt', 'email' => 'amt_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'image' => '', 'admin_role_id' => null])->save();
        $this->actingAs($admin, 'admin');

        return '/' . config('hellotree.cms_route_prefix');
    }

    /** Exactly what the browser would post from the CMS order form. */
    private function formPayload(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8">' . $html);
        $xpath = new \DOMXPath($dom);
        $pairs = [];
        foreach ($xpath->query('//form[.//*[@name="statuses_id"]]//*[@name]') as $field) {
            $name = $field->getAttribute('name');
            if ($field->nodeName === 'select') {
                foreach ($xpath->query('.//option[@selected]', $field) as $option) {
                    $pairs[] = urlencode($name) . '=' . urlencode($option->getAttribute('value'));
                }
            } elseif (!in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) || $field->hasAttribute('checked')) {
                $pairs[] = urlencode($name) . '=' . urlencode($field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value'));
            }
        }
        parse_str(implode('&', $pairs), $payload);

        return $payload;
    }

    /** @return array<string,array{0:bool}> */
    public static function approvalProvider(): array
    {
        return ['the order form' => [false], 'the bulk bar' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('approvalProvider')]
    public function test_a_custom_order_survives_cms_approval_and_buys_the_right_amount(bool $bulk): void
    {
        $user = $this->buyer();
        $this->buy($user, '5.5')->assertCreated();
        $order = Order::where('users_id', $user->id)->firstOrFail();
        $asked = $order->recipient_inputs;

        $prefix = $this->asStaff();
        // Staff see what they are approving.
        $this->get("{$prefix}/orders")->assertOk()->assertSee('Amount: $5.5');
        $form = $this->get("{$prefix}/orders/{$order->id}/edit")->assertOk()->assertSee('Amount: $5.5');

        if ($bulk) {
            $this->put("{$prefix}/orders/bulk-status", ['ids' => (string) $order->id, 'statuses_id' => Order::STATUS_APPROVED])->assertSessionHasNoErrors();
        } else {
            $payload = $this->formPayload($form->getContent());
            $this->assertArrayHasKey('recipient_phone_number', $payload);
            $this->put("{$prefix}/orders/{$order->id}", ['statuses_id' => Order::STATUS_APPROVED] + $payload)->assertSessionHasNoErrors();
        }

        $order = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->statuses_id);
        $this->assertSame($asked, $order->recipient_inputs);

        // Now the real connector, against a faked supplier.
        config(['services.umanage.base_url' => 'https://u.test', 'services.umanage.key' => 'k', 'services.umanage.secret' => 's', 'services.umanage.store_id' => 14, 'services.umanage.lbp_per_usd' => 89500]);
        $second = 'pending';
        Http::fake(function ($request) use (&$second) {
            $row = fn (int $id, string $amount, string $status) => ['order_id' => $id, 'order_type' => 'sms_credit', 'product_code' => $amount,
                'carrier_type' => 'alfa', 'status' => $status, 'recipient_phone' => '71123456', 'app_user_reference' => null, 'created_at' => 'x'];

            return Http::response($request->method() === 'POST'
                ? ['success' => true, 'order' => ['order_id' => 100, 'status' => 'pending']]
                : ['success' => true, 'orders' => [$row(101, '2.5', $second), $row(100, '3', 'completed')]]);
        });

        $fulfillment = app(SupplierOrderFulfillment::class);
        $fulfillment->fulfill($order);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['product_code'] === '5.5' && $r['recipient_phone'] === '71123456');
        $this->assertSame('sms-credit:100', $order->fresh()->external_order_id);

        // Half of it failed: never refunded, never called delivered.
        $second = 'failed';
        $fulfillment->refreshStatus($order->fresh());
        $this->assertSame('pending', $order->fresh()->external_status);
        $this->assertSame(Order::STATUS_APPROVED, (int) $order->fresh()->statuses_id);
        $this->assertEqualsWithDelta(93.5, (float) $user->fresh()->credits_balance, 0.0001);

        $second = 'completed';
        $fulfillment->refreshStatus($order->fresh());
        $this->assertSame('completed', $order->fresh()->external_status);
        $this->assertEqualsWithDelta(93.5, (float) $user->fresh()->credits_balance, 0.0001);
    }
}
