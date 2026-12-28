<?php

namespace Tests\Feature\Cms;

use App\CreditLedgerEntry;
use App\CreditsTransfer;
use App\CreditsType;
use App\Models\User;
use App\Order;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Amounts at the edge of what the columns hold, and corrections on records whose customer
 * is deleted or whose order a supplier already has (QA OM-008, 013, 015, 016, 017, 019).
 */
class MoneyEdgeRulesTest extends TestCase
{
    use CreatesCatalog;

    /** Just under what `users.credits_balance` decimal(12,3) can hold. */
    private const NEAR_LIMIT = 999999990.0;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Edge Admin';
        $admin->email = 'edge_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function user(float $balance = 100): User
    {
        return User::create([
            'username' => 'edge_' . uniqid(), 'email' => 'edge_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'), 'email_verified' => 1, 'credits_balance' => $balance,
            'total_purchases' => 0, 'received_amount' => 0, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function transfer(User $user, float $amount = 10, int $status = CreditsTransfer::STATUS_PENDING): CreditsTransfer
    {
        return CreditsTransfer::create([
            'users_id' => $user->id, 'amount' => $amount,
            'credits_types_id' => CreditsType::create(['slug' => 'edge-' . uniqid()])->id,
            'statuses_id' => $status, 'credits_applied_status' => $status, 'receipt_image' => 'receipts/x.png',
        ]);
    }

    private function url(string $path): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/' . $path;
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin(), 'admin');
    }

    private function requestTopup(User $user, string $amount)
    {
        Storage::fake('private');
        Sanctum::actingAs($user);

        return $this->post('/api/transfer-credit-request', [
            'amount' => $amount,
            'credits_types_id' => CreditsType::create(['slug' => 'edge-' . uniqid()])->id,
            'receipt_image' => UploadedFile::fake()->image('receipt.png'),
        ], ['Accept' => 'application/json']);
    }

    // --- What a customer may ask for -------------------------------------------------

    public function test_a_topup_request_with_a_third_decimal_is_refused(): void
    {
        $user = $this->user();

        $this->requestTopup($user, '10.555')->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(0, CreditsTransfer::where('users_id', $user->id)->count());
    }

    public function test_a_topup_request_larger_than_the_limit_is_refused(): void
    {
        $user = $this->user();

        $this->requestTopup($user, '1000000000')->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(0, CreditsTransfer::where('users_id', $user->id)->count());
    }

    public function test_an_ordinary_topup_request_is_still_accepted(): void
    {
        $user = $this->user();

        $this->requestTopup($user, '10.50')->assertSuccessful();

        $this->assertEquals(10.5, (float) CreditsTransfer::where('users_id', $user->id)->value('amount'));
    }

    // --- A credit the balance cannot hold --------------------------------------------

    public function test_a_topup_the_balance_cannot_hold_is_refused_and_stays_pending(): void
    {
        $user = $this->user(self::NEAR_LIMIT);
        $transfer = $this->transfer($user, 100);

        $this->asAdmin()->put($this->url("credits-transfer/{$transfer->id}"), [
            'statuses_id' => CreditsTransfer::STATUS_APPROVED,
            'users_id' => $user->id, 'amount' => 100, 'credits_types_id' => $transfer->credits_types_id,
        ])->assertSessionHasErrors('statuses_id');

        $this->assertSame(CreditsTransfer::STATUS_PENDING, (int) $transfer->fresh()->statuses_id);
        $this->assertEquals(self::NEAR_LIMIT, (float) $user->fresh()->credits_balance);
        $this->assertSame(0, CreditLedgerEntry::where('user_id', $user->id)->count());
    }

    public function test_a_bulk_approval_carries_on_past_a_topup_that_cannot_be_credited(): void
    {
        $first = $this->user(0);
        $full = $this->user(self::NEAR_LIMIT);
        $last = $this->user(0);
        $transfers = [$this->transfer($first, 10), $this->transfer($full, 100), $this->transfer($last, 20)];

        $this->asAdmin()->put($this->url('credits-transfer/bulk-status'), [
            'ids' => implode(',', array_map(fn ($t) => $t->id, $transfers)),
            'statuses_id' => CreditsTransfer::STATUS_APPROVED,
        ])->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, '2 updated') && str_contains($m, '#' . $transfers[1]->id));

        $this->assertEquals(10.0, (float) $first->fresh()->credits_balance);
        $this->assertEquals(20.0, (float) $last->fresh()->credits_balance, 'the rows after the refused one were left untouched');
        $this->assertSame(CreditsTransfer::STATUS_PENDING, (int) $transfers[1]->fresh()->statuses_id);
    }

    public function test_any_error_while_crediting_puts_the_status_back(): void
    {
        $user = $this->user(0);
        $transfer = $this->transfer($user, 10);
        CreditLedgerEntry::creating(function () {
            throw new \RuntimeException('disk full');
        });

        $this->asAdmin()->put($this->url("credits-transfer/{$transfer->id}"), [
            'statuses_id' => CreditsTransfer::STATUS_APPROVED,
            'users_id' => $user->id, 'amount' => 10, 'credits_types_id' => $transfer->credits_types_id,
        ])->assertSessionHasErrors('statuses_id');

        $this->assertSame(CreditsTransfer::STATUS_PENDING, (int) $transfer->fresh()->statuses_id, 'shown as Approved with nothing credited');
        $this->assertEquals(0.0, (float) $user->fresh()->credits_balance);
    }

    public function test_any_error_while_refunding_an_order_puts_the_status_back(): void
    {
        $user = $this->user(0);
        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $this->createVariation(10)->id, 'quantity' => 1, 'total_price' => 10,
            'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING,
        ]);
        CreditLedgerEntry::creating(function () {
            throw new \RuntimeException('disk full');
        });

        $this->asAdmin()->put($this->url("orders/{$order->id}"), ['statuses_id' => Order::STATUS_REJECTED])
            ->assertSessionHasErrors('statuses_id');

        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->statuses_id, 'shown as Rejected with nothing refunded');
        $this->assertEquals(0.0, (float) $user->fresh()->credits_balance);
    }

    public function test_a_balance_adjustment_the_balance_cannot_hold_is_refused_with_a_message(): void
    {
        $user = $this->user(self::NEAR_LIMIT);

        $this->asAdmin()->put($this->url("users/{$user->id}/balance"), [
            'amount' => '100', 'reason' => 'Test', 'token' => (string) Str::uuid(),
        ])->assertSessionHasErrors('amount');

        $this->assertEquals(self::NEAR_LIMIT, (float) $user->fresh()->credits_balance);
    }

    public function test_a_balance_with_a_third_decimal_can_be_cleared(): void
    {
        $user = $this->user(98.574);

        $this->asAdmin()->put($this->url("users/{$user->id}/balance"), [
            'amount' => '-98.574', 'reason' => 'Closing the account', 'token' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $this->assertEquals(0.0, (float) $user->fresh()->credits_balance);
    }

    public function test_the_balance_page_shows_the_third_decimal(): void
    {
        $user = $this->user(64.954);

        $this->asAdmin()->get($this->url("users/{$user->id}/balance"))->assertOk()->assertSee('64.954');
    }

    // --- Deleted customers -----------------------------------------------------------

    public function test_a_deleted_customers_pending_topup_can_be_rejected_from_its_form(): void
    {
        $user = $this->user();
        $transfer = $this->transfer($user, 10);
        $user->delete();

        // The form's customer list leaves out deleted accounts, so it posts no owner.
        $this->asAdmin()->put($this->url("credits-transfer/{$transfer->id}"), [
            'statuses_id' => CreditsTransfer::STATUS_REJECTED,
            'amount' => 10, 'credits_types_id' => $transfer->credits_types_id,
        ])->assertSessionHasNoErrors();

        $fresh = $transfer->fresh();
        $this->assertSame(CreditsTransfer::STATUS_REJECTED, (int) $fresh->statuses_id);
        $this->assertSame($user->id, (int) $fresh->users_id, 'the owner was lost with the save');
    }

    public function test_a_deleted_customers_rejected_order_cannot_be_charged_again(): void
    {
        $user = $this->user();
        $order = Order::create([
            'users_id' => $user->id, 'product_variation_id' => $this->createVariation(10)->id, 'quantity' => 1, 'total_price' => 10,
            'statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED,
        ]);
        $user->delete();

        $this->asAdmin()->put($this->url("orders/{$order->id}"), ['statuses_id' => Order::STATUS_PENDING])
            ->assertSessionHasErrors('statuses_id');

        $this->assertSame(Order::STATUS_REJECTED, (int) $order->fresh()->statuses_id);
        $this->assertEquals(100.0, (float) User::withTrashed()->find($user->id)->credits_balance);
    }

    public function test_a_deleted_customers_rejected_topup_cannot_be_reopened_as_pending_then_approved(): void
    {
        $user = $this->user();
        $transfer = $this->transfer($user, 10, CreditsTransfer::STATUS_REJECTED);
        $user->delete();

        $this->asAdmin()->put($this->url('credits-transfer/bulk-status'), [
            'ids' => (string) $transfer->id, 'statuses_id' => CreditsTransfer::STATUS_APPROVED,
        ]);

        $this->assertEquals(100.0, (float) User::withTrashed()->find($user->id)->credits_balance);
    }

    // --- An order the supplier already has -------------------------------------------

    public function test_the_recipient_id_cannot_change_once_a_supplier_has_the_order(): void
    {
        $order = Order::create([
            'users_id' => $this->user()->id, 'product_variation_id' => $this->createVariation(10, \App\Product::TYPE_USER_ID)->id,
            'quantity' => 1, 'total_price' => 10, 'recipient_user' => 'player-1',
            'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
            'external_source' => 'yassen', 'external_order_id' => 'ID_9', 'external_status' => 'pending',
        ]);

        $this->asAdmin()->put($this->url("orders/{$order->id}"), [
            'statuses_id' => Order::STATUS_APPROVED, 'recipient_user' => 'player-2',
        ])->assertSessionHasErrors('recipient_user');

        $this->assertSame('player-1', $order->fresh()->recipient_user);
    }

    public function test_the_recipient_id_can_still_be_corrected_before_the_order_is_sent(): void
    {
        $order = Order::create([
            'users_id' => $this->user()->id, 'product_variation_id' => $this->createVariation(10, \App\Product::TYPE_USER_ID)->id,
            'quantity' => 1, 'total_price' => 10, 'recipient_user' => 'player-1',
            'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING,
        ]);

        $this->asAdmin()->put($this->url("orders/{$order->id}"), [
            'statuses_id' => Order::STATUS_PENDING, 'recipient_user' => 'player-2',
        ])->assertSessionHasNoErrors();

        $this->assertSame('player-2', $order->fresh()->recipient_user);
    }
}
