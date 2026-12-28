<?php

namespace Tests\Feature\Suppliers;

use App\BycelPurchase;
use App\Models\User;
use App\Order;
use Hellotreedigital\Cms\Models\Admin;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Abandon & refund and Assign were offered only for ambiguous purchases, but the routes took
 * any id: abandoning a delivered purchase refunded the customer while they kept the PIN.
 * Regression from the 2026-11 security audit (run-2).
 */
class BycelManualDecisionGuardTest extends TestCase
{
    use CreatesCatalog;

    private function superAdmin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Super';
        $admin->email = 'super_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    /** @return array{0: User, 1: Order, 2: BycelPurchase} */
    private function purchase(string $state, ?int $merchantPurchaseId = null): array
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

        $uuid = (string) \Illuminate\Support\Str::uuid();
        $order = Order::create([
            'users_id' => $user->id,
            'product_variation_id' => $this->createVariation(25.00)->id,
            'quantity' => 1,
            'total_price' => 25.00,
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
            'external_source' => 'bycel',
            'external_order_uuid' => $uuid,
            'external_order_id' => 'voucher:' . ($merchantPurchaseId ?? $uuid),
            'external_status' => $merchantPurchaseId ? 'completed' : 'pending',
            'code' => $merchantPurchaseId ? '<ul><li>DUMMY-PIN</li></ul>' : null,
        ]);

        $purchase = BycelPurchase::create([
            'order_id' => $order->id,
            'order_uuid' => $uuid,
            'family' => 'voucher',
            'product_id' => '11',
            'watermark_id' => 100,
            'merchant_purchase_id' => $merchantPurchaseId,
            'state' => $state,
            'snapshot' => [],
        ]);

        return [$user, $order, $purchase];
    }

    public function test_abandoning_a_claimed_purchase_changes_nothing(): void
    {
        [$user, $order, $purchase] = $this->purchase(BycelPurchase::STATE_CLAIMED, 150);

        $this->actingAs($this->superAdmin(), 'admin')
            ->put('/admin/supplier-health/bycel/' . $purchase->id . '/abandon')
            ->assertRedirect();

        $this->assertSame(BycelPurchase::STATE_CLAIMED, $purchase->refresh()->state);
        $this->assertEquals(Order::STATUS_APPROVED, $order->refresh()->statuses_id);
        $this->assertEquals(0, (float) $user->refresh()->credits_balance);
    }

    public function test_abandoning_an_ambiguous_purchase_still_refunds(): void
    {
        [$user, $order, $purchase] = $this->purchase(BycelPurchase::STATE_AMBIGUOUS);

        $this->actingAs($this->superAdmin(), 'admin')
            ->put('/admin/supplier-health/bycel/' . $purchase->id . '/abandon')
            ->assertRedirect();

        $this->assertSame(BycelPurchase::STATE_ABANDONED, $purchase->refresh()->state);
        $this->assertEquals(Order::STATUS_REJECTED, $order->refresh()->statuses_id);
        $this->assertEquals(25, (float) $user->refresh()->credits_balance);
    }

    public function test_assigning_a_row_to_an_abandoned_purchase_changes_nothing(): void
    {
        [, $order, $purchase] = $this->purchase(BycelPurchase::STATE_ABANDONED);
        $purchase->forceFill(['report_row' => ['candidates' => [['MerchantPurchaseId' => 888]]]])->save();
        // A live report row, so that only the state check can stop the claim.
        config(['services.bycel.base_url' => 'https://bycel.test', 'services.bycel.key' => 'k']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            ['MerchantPurchaseId' => 888, 'PinCode' => 'DUMMY-PIN-888', 'Serial' => '1'],
        ], 200)]);

        $this->actingAs($this->superAdmin(), 'admin')
            ->put('/admin/supplier-health/bycel/' . $purchase->id . '/claim/888')
            ->assertRedirect();

        $this->assertSame(BycelPurchase::STATE_ABANDONED, $purchase->refresh()->state);
        $this->assertNull($purchase->merchant_purchase_id);
        $this->assertNull($order->refresh()->code);
    }

    /** Staff marked the order delivered while Bycel was selling the voucher, then assign its row. */
    private function assign(?string $storedCode = null): array
    {
        [$user, $order, $purchase] = $this->purchase(BycelPurchase::STATE_AMBIGUOUS);
        $purchase->forceFill(['report_row' => ['candidates' => [['MerchantPurchaseId' => 888]]]])->save();
        $order->forceFill(['external_status' => 'completed', 'code' => $storedCode])->save();
        config(['services.bycel.base_url' => 'https://bycel.test', 'services.bycel.key' => 'k']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            ['MerchantPurchaseId' => 888, 'PinCode' => 'PIN-888', 'Serial' => 'S1'],
        ], 200)]);
        \Illuminate\Support\Facades\Mail::fake();

        $this->actingAs($this->superAdmin(), 'admin')
            ->put('/admin/supplier-health/bycel/' . $purchase->id . '/claim/888')
            ->assertRedirect();

        return [$order->refresh(), (string) session('success'), $user];
    }

    public function test_an_assigned_code_is_stored_on_an_order_marked_delivered_without_one(): void
    {
        [$order, $message, $user] = $this->assign();

        $this->assertStringContainsString('<li>PIN-888</li>', (string) $order->code);
        $this->assertSame('voucher:888', $order->external_order_id);
        $this->assertStringContainsString('already marked delivered', $message);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('order_customer_notifications')->where('order_id', $order->id)->count());
    }

    public function test_an_assigned_code_does_not_replace_the_one_the_customer_has(): void
    {
        [$order, $message] = $this->assign('<ul><li>STAFF-1</li></ul>');

        $this->assertSame('<ul><li>STAFF-1</li></ul>', $order->code);
        $this->assertStringContainsString('PIN-888', (string) $order->external_response['unused_code']);
        $this->assertStringContainsString('PIN-888', $message, 'staff are the only ones who can still use it');
        $this->assertStringContainsString('not given to the customer', $message);
    }

    public function test_assigning_the_code_staff_already_typed_changes_nothing(): void
    {
        [$order, $message] = $this->assign('<ul><li>PIN-888</li></ul>');

        $this->assertSame('<ul><li>PIN-888</li></ul>', $order->code);
        $this->assertArrayNotHasKey('unused_code', (array) $order->external_response);
        $this->assertStringNotContainsString('not given', $message);
    }

    /** The hour counts from the request that may still be running, not from the first try. */
    public function test_a_second_try_sent_just_now_cannot_be_abandoned(): void
    {
        [$user, $order, $purchase] = $this->purchase(BycelPurchase::STATE_SENT);
        \Illuminate\Support\Facades\DB::table('bycel_purchases')->where('id', $purchase->id)
            ->update(['created_at' => now()->subHours(2), 'request_at' => now()]);
        $admin = $this->superAdmin();

        $this->actingAs($admin, 'admin')->get('/admin/supplier-health')->assertOk()
            ->assertDontSee('/supplier-health/bycel/' . $purchase->id . '/abandon');
        $this->actingAs($admin, 'admin')->put('/admin/supplier-health/bycel/' . $purchase->id . '/abandon');
        $this->assertSame(BycelPurchase::STATE_SENT, $purchase->refresh()->state);
        $this->assertEquals(0, (float) $user->refresh()->credits_balance);

        \Illuminate\Support\Facades\DB::table('bycel_purchases')->where('id', $purchase->id)->update(['request_at' => now()->subMinutes(61)]);
        $this->actingAs($admin, 'admin')->get('/admin/supplier-health')
            ->assertSee('/supplier-health/bycel/' . $purchase->id . '/abandon')
            ->assertSee(now()->subMinutes(61)->format('Y-m-d H:i'));
        $this->actingAs($admin, 'admin')->put('/admin/supplier-health/bycel/' . $purchase->id . '/abandon');
        $this->assertSame(BycelPurchase::STATE_ABANDONED, $purchase->refresh()->state);
        $this->assertEquals(25, (float) $user->refresh()->credits_balance);
    }

    /** A proven gate rejection bought nothing, so the job retry re-opens the same row. */
    public function test_a_failed_intent_can_be_reopened_for_a_retry(): void
    {
        [, $order, $purchase] = $this->purchase(BycelPurchase::STATE_FAILED);

        // openIntent() refuses to run inside a transaction, which every test is.
        $ledger = new class extends \App\Services\Bycel\BycelPurchaseLedger {
            public function reopen(Order $order): BycelPurchase
            {
                return $this->writeIntent($order, 'voucher', '11', [], 200, null, (string) $order->external_order_uuid);
            }
        };

        $reopened = $ledger->reopen($order);

        $this->assertSame($purchase->id, $reopened->id);
        $this->assertSame(BycelPurchase::STATE_SENT, $reopened->state);
        $this->assertEquals(200, $reopened->watermark_id);
    }

    public static function typedCodes(): array
    {
        return [
            'spaces' => ['<ul><li>PIN 888</li></ul>', true],
            'other dashes and a word' => ['<ul><li>Code: P-I-N 8 8 8</li></ul>', true],
            'on the second line' => ['<ul><li>Alfa $5</li><li>PIN 888</li></ul>', true],
            'a longer code' => ['<ul><li>PIN-8881</li></ul>', false],
            'only half of it' => ['<ul><li>888</li></ul>', false],
            'two codes that read like it together' => ['<ul><li>PIN</li><li>888</li></ul>', false],
        ];
    }

    /** Staff type a code in groups. Called "another code", it could be given to somebody else. */
    #[\PHPUnit\Framework\Attributes\DataProvider('typedCodes')]
    public function test_the_same_code_in_other_groups_is_recognised(string $stored, bool $same): void
    {
        [$order, $message] = $this->assign($stored);

        $this->assertSame($stored, $order->code);
        $this->assertSame($same, !array_key_exists('unused_code', (array) $order->external_response));
        $this->assertStringContainsString($same ? 'already had this code' : 'not given to the customer', $message);
    }
}
