<?php

namespace Tests\Feature\Cms;

use App\CreditsTransfer;
use App\CreditsType;
use App\Http\Controllers\Cms\KycController;
use App\Models\User;
use App\Order;
use App\Services\Orders\OrderOutcomeNotifier;
use App\UserNotification;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** The email and the in-app message a customer gets when staff decide a top-up or a verification. */
class DecisionMailTest extends TestCase
{
    use CreatesCatalog;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::mailer()->getSymfonyTransport()->flush();
    }

    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Decision Admin';
        $admin->email = 'decision_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function user(int $verification = User::VERIFICATION_APPROVED): User
    {
        return User::create([
            'username' => 'decision_' . uniqid(),
            'email' => 'decision_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => $verification,
        ]);
    }

    private function topUp(User $user): CreditsTransfer
    {
        return CreditsTransfer::create([
            'users_id' => $user->id,
            'amount' => 12.5,
            'credits_types_id' => CreditsType::create(['slug' => 'decision-' . uniqid()])->id,
            'statuses_id' => CreditsTransfer::STATUS_PENDING,
            'credits_applied_status' => CreditsTransfer::STATUS_PENDING,
            'receipt_image' => 'receipts/x.png',
        ]);
    }

    private function decide(CreditsTransfer $transfer, int $status, ?string $reason = null, string $browser = 'en'): void
    {
        $this->actingAs($this->admin(), 'admin')->put('/' . config('hellotree.cms_route_prefix') . "/credits-transfer/{$transfer->id}", [
            'users_id' => $transfer->users_id,
            'amount' => $transfer->amount,
            'credits_types_id' => $transfer->credits_types_id,
            'statuses_id' => $status,
            'rejected_reason' => $reason,
        ], ['Accept-Language' => $browser])->assertSessionHasNoErrors()->assertOk();

        $this->assertSame($status, (int) $transfer->fresh()->statuses_id);
    }

    private function decideKyc(User $user, int $status, ?string $reason = null): void
    {
        $this->actingAs($this->admin(), 'admin')->put('/' . config('hellotree.cms_route_prefix') . "/kyc-queue/{$user->id}", [
            'verification_statuses_id' => $status,
            'rejection_reason' => $reason,
            'reviewed_fingerprint' => KycController::fingerprint($user->fresh()),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @return array<int, string> the subjects sent, in order */
    private function subjects(): array
    {
        return collect(Mail::mailer('array')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage()->getSubject())->values()->all();
    }

    private function mailServer(bool $up): void
    {
        config([
            'mail.default' => $up ? 'array' : 'refusing',
            'mail.mailers.refusing' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1],
        ]);
    }

    private function useRealQueue(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->delete();
    }

    private function runQueue(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 3]);
    }

    /** @return array<string, array{string, int}> */
    public static function decisions(): array
    {
        return [
            'top-up approved' => ['credits_approved', CreditsTransfer::STATUS_APPROVED],
            'top-up rejected' => ['credits_rejected', CreditsTransfer::STATUS_REJECTED],
            'documents approved' => ['kyc_approved', User::VERIFICATION_APPROVED],
            'documents rejected' => ['kyc_rejected', User::VERIFICATION_REJECTED],
        ];
    }

    #[DataProvider('decisions')]
    public function test_a_mail_the_server_refuses_once_is_sent_later_and_only_once(string $subject, int $status): void
    {
        $this->useRealQueue();
        $this->mailServer(up: false);

        if (str_starts_with($subject, 'kyc')) {
            $this->decideKyc($this->user(User::VERIFICATION_PENDING), $status, 'Blurry');
        } else {
            $this->decide($this->topUp($this->user()), $status, 'Blurry');
        }
        $this->runQueue();
        $this->assertSame([], $this->subjects());

        $this->mailServer(up: true);
        $this->travel(2)->minutes();
        $this->runQueue();
        $this->travel(2)->hours();
        $this->runQueue();

        $this->assertSame([__("emails.subjects.{$subject}")], $this->subjects());
    }

    /** Staff corrected themselves while the first mail was still waiting for the mail server. */
    public function test_a_late_mail_does_not_announce_a_decision_that_was_reversed(): void
    {
        $this->useRealQueue();
        $this->mailServer(up: false);
        $transfer = $this->topUp($this->user());
        $this->decide($transfer, CreditsTransfer::STATUS_REJECTED, 'Blurry');
        $this->runQueue();

        $this->mailServer(up: true);
        $this->decide($transfer, CreditsTransfer::STATUS_APPROVED);
        $this->travel(2)->hours();
        $this->runQueue();

        $this->assertSame([__('emails.subjects.credits_approved')], $this->subjects());
    }

    public function test_the_mail_language_does_not_follow_the_staff_browser(): void
    {
        $this->decide($this->topUp($this->user()), CreditsTransfer::STATUS_APPROVED, null, 'ar');

        $this->assertSame([__('emails.subjects.credits_approved', [], 'en')], $this->subjects());
    }

    /** setLocale() overwrites config('app.locale'), so reading that back gave the request's language. */
    public function test_an_order_mail_sent_inside_an_arabic_request_keeps_the_site_language(): void
    {
        app()->setLocale('ar');
        $user = $this->user();
        $order = Order::create([
            'users_id' => $user->id,
            'product_variation_id' => $this->createVariation(5)->id,
            'quantity' => 1,
            'total_price' => 5,
            'statuses_id' => Order::STATUS_APPROVED,
            'credits_applied_status' => Order::STATUS_APPROVED,
        ]);
        app(OrderOutcomeNotifier::class)->delivered($order->id, OrderOutcomeNotifier::TRIGGER_SUPPLIER_COMPLETED);

        $this->assertSame([__('emails.subjects.order_completed', [], 'en')], $this->subjects());
        $this->assertSame('ar', app()->getLocale());
        $this->assertSame(
            __('notifications.order_completed', [], 'en'),
            UserNotification::where('users_id', $user->id)->value('data')['message']
        );
    }

    public function test_approving_a_top_up_rejected_by_mistake_drops_the_old_reason(): void
    {
        $user = $this->user();
        $transfer = $this->topUp($user);
        $this->decide($transfer, CreditsTransfer::STATUS_REJECTED, 'Receipt is blurry');
        $this->decide($transfer, CreditsTransfer::STATUS_APPROVED, 'Receipt is blurry');

        Sanctum::actingAs($user);
        $messages = collect($this->getJson('/api/en/user/notifications')->assertOk()->json('notifications'))->pluck('message', 'type');

        $this->assertStringContainsString('Receipt is blurry', $messages['credit_rejected']);
        $this->assertStringNotContainsString('Receipt is blurry', $messages['credit_approved']);
    }
}
