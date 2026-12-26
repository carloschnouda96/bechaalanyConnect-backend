<?php

namespace Tests\Feature\Orders;

use App\CreditLedgerEntry;
use App\FixedSetting;
use App\Jobs\SendOrderOutcomeMailJob;
use App\Models\User;
use App\Order;
use App\OrderCustomerNotification;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * A checkout whose reply is lost must not become a second paid order when the customer
 * tries again (QA OM-001), and one temporary mail error must not lose the customer's
 * order email (QA OM-004).
 */
class StorefrontCheckoutRetryTest extends TestCase
{
    use CreatesCatalog;

    private function buyer(): User
    {
        return User::create([
            'username' => 'retry_' . uniqid(),
            'email' => 'retry_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function checkout(User $user, int $variationId, array $extra = [])
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/en/save-order', $extra + [
            'product_variation_id' => $variationId,
            'quantity' => 1,
        ]);
    }

    public function test_repeating_a_checkout_with_the_same_key_returns_the_first_order_and_charges_once(): void
    {
        $user = $this->buyer();
        $variation = $this->createVariation(5);
        $key = 'b6f1c2d4-0a3e-4f57-9c1b-2d7e8a9f0b11';

        $first = $this->checkout($user, $variation->id, ['idempotency_key' => $key]);
        $second = $this->checkout($user, $variation->id, ['idempotency_key' => $key]);

        $first->assertStatus(201);
        $second->assertStatus(200);
        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, Order::where('users_id', $user->id)->count());
        $this->assertSame(1, CreditLedgerEntry::where('user_id', $user->id)->count());
        $this->assertEquals(95, (float) $user->fresh()->credits_balance);
    }

    public function test_a_new_key_is_a_new_order(): void
    {
        $user = $this->buyer();
        $variation = $this->createVariation(5);

        $this->checkout($user, $variation->id, ['idempotency_key' => 'aaaaaaaa-0000-4000-8000-000000000001'])->assertStatus(201);
        $this->checkout($user, $variation->id, ['idempotency_key' => 'aaaaaaaa-0000-4000-8000-000000000002'])->assertStatus(201);

        $this->assertSame(2, Order::where('users_id', $user->id)->count());
    }

    public function test_a_checkout_without_a_key_still_works(): void
    {
        $user = $this->buyer();

        $this->checkout($user, $this->createVariation(5)->id)->assertStatus(201);
    }

    public function test_a_malformed_key_is_refused_before_any_debit(): void
    {
        $user = $this->buyer();

        $this->checkout($user, $this->createVariation(5)->id, ['idempotency_key' => 'short'])->assertStatus(422);
        $this->assertEquals(100, (float) $user->fresh()->credits_balance);
    }

    public function test_the_storefront_key_cannot_collide_with_a_reseller_reference(): void
    {
        $user = $this->buyer();
        $variation = $this->createVariation(5);
        $key = 'cccccccc-0000-4000-8000-000000000003';
        Order::create([
            'users_id' => $user->id, 'product_variation_id' => $variation->id, 'quantity' => 1, 'total_price' => 5,
            'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING,
            'client_order_id' => $key, 'source' => 'api',
        ]);

        $this->checkout($user, $variation->id, ['idempotency_key' => $key])->assertStatus(201);
    }

    public function test_the_admin_mail_is_not_sent_before_the_checkout_reply_is_built(): void
    {
        // current() memoises the row for the whole process; set it there and put it back.
        $settings = FixedSetting::current();
        $before = $settings->admin_email;
        $settings->admin_email = 'orders-admin@example.test';
        $user = $this->buyer();
        $variation = $this->createVariation(5);
        Mail::mailer()->getSymfonyTransport()->flush();

        $sentDuringRequest = null;
        app()->terminating(function () use (&$sentDuringRequest) {
            // Registered before the request, so it runs before the mail callback.
            $sentDuringRequest ??= count(Mail::mailer()->getSymfonyTransport()->messages());
        });

        try {
            $this->checkout($user, $variation->id)->assertStatus(201);
        } finally {
            $settings->admin_email = $before;
        }

        $this->assertSame(0, $sentDuringRequest, 'the admin mail was sent inside the checkout request');
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages(), 'the admin mail was never sent');
    }

    public function test_a_failed_send_releases_its_lease_so_the_retry_can_send(): void
    {
        $order = Order::create([
            'users_id' => $this->buyer()->id, 'product_variation_id' => $this->createVariation(5)->id, 'quantity' => 1,
            'total_price' => 5, 'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
        ]);
        $row = OrderCustomerNotification::create([
            'order_id' => $order->id, 'kind' => 'delivered', 'idempotency_key' => 'k:lease:' . uniqid(),
            'trigger' => 'admin_approve', 'mail_queued_at' => now(),
        ]);
        Mail::mailer()->getSymfonyTransport()->flush();

        $realMailer = Mail::getFacadeRoot();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('451 try again later'));
        try {
            (new SendOrderOutcomeMailJob($row->id))->handle();
            $this->fail('the send error must reach the queue so the job is retried');
        } catch (\RuntimeException $e) {
            $this->assertSame('451 try again later', $e->getMessage());
        }
        Mail::swap($realMailer);

        // The queue retries after 60 s, well inside the two-minute lease.
        $this->assertNull($row->fresh()->sending_until, 'the lease outlived the failed send');

        (new SendOrderOutcomeMailJob($row->id))->handle();

        $this->assertNotNull($row->fresh()->mailed_at);
    }

    public function test_the_retry_command_picks_up_mail_that_stalled_without_an_error(): void
    {
        $order = Order::create([
            'users_id' => $this->buyer()->id, 'product_variation_id' => $this->createVariation(5)->id, 'quantity' => 1,
            'total_price' => 5, 'statuses_id' => Order::STATUS_APPROVED, 'credits_applied_status' => Order::STATUS_APPROVED,
        ]);
        $stalled = OrderCustomerNotification::create([
            'order_id' => $order->id, 'kind' => 'delivered', 'idempotency_key' => 'k:stalled:' . uniqid(),
            'trigger' => 'admin_approve', 'mail_queued_at' => now()->subHours(3), 'mail_attempts' => 1,
        ]);

        Queue::fake();
        $this->artisan('orders:outcome-mail:retry')->assertSuccessful();

        Queue::assertPushed(SendOrderOutcomeMailJob::class, fn ($job) => $job->notificationId === $stalled->id);
    }
}
