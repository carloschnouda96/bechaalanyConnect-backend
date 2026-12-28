<?php

namespace Tests\Feature;

use App\FixedSetting;
use App\Models\User;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The mail timeout is 15 s and the storefront gives up after 10, so a mail sent before the
 * reply turned a slow mail server into "it failed" for something already saved. For an API
 * key that also lost the only display of the key.
 */
class MailAfterReplyTest extends TestCase
{
    private const PASSWORD = 'Original-Password1';

    private mixed $staffAddress;

    /** FixedSetting::current() is kept for the whole process, so its object is changed and put back. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->staffAddress = FixedSetting::current()->admin_email;
        FixedSetting::current()->admin_email = 'staff@example.test';
    }

    protected function tearDown(): void
    {
        FixedSetting::current()->admin_email = $this->staffAddress;

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function requests(): array
    {
        return [
            'identity documents' => ['kyc', 'en'],
            'api key' => ['key', 'en'],
            'password' => ['password', 'en'],
            'password, Arabic' => ['password', 'ar'],
            'contact form' => ['contact', 'en'],
        ];
    }

    #[DataProvider('requests')]
    public function test_the_reply_does_not_wait_for_the_mail(string $request, string $locale): void
    {
        Storage::fake('private');
        $user = User::create([
            'username' => 'reply_' . uniqid(),
            'email' => 'reply_' . uniqid() . '@example.test',
            'password' => bcrypt(self::PASSWORD),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => $request === 'kyc' ? User::VERIFICATION_UNSUBMITTED : User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['api_enabled' => true])->save();
        Sanctum::actingAs($user);

        $mail = Mail::mailer()->getSymfonyTransport();
        $mail->flush();
        $sentAtReply = null;
        Event::listen(RequestHandled::class, function () use ($mail, &$sentAtReply) {
            $sentAtReply = count($mail->messages());
        });

        $response = match ($request) {
            'kyc' => $this->post("/api/{$locale}/kyc/submit", [
                'id_front' => UploadedFile::fake()->image('f.jpg'),
                'id_back' => UploadedFile::fake()->image('b.jpg'),
                'selfie' => UploadedFile::fake()->image('s.jpg'),
            ], ['Accept' => 'application/json']),
            'key' => $this->postJson('/api/user/api-keys', ['name' => 'k', 'current_password' => self::PASSWORD]),
            'password' => $this->putJson("/api/{$locale}/change-password", [
                'current_password' => self::PASSWORD,
                'new_password' => 'Second-Password2',
                'new_password_confirmation' => 'Second-Password2',
            ]),
            'contact' => $this->postJson('/api/contact-form-submit', [
                'name' => 'Visitor', 'email' => 'visitor@example.test', 'phone' => '1', 'subject' => 'Question', 'message' => 'Hello',
            ]),
        };

        $response->assertSuccessful();
        $this->assertSame(0, $sentAtReply, 'the reply waited for the mail');
        $this->assertCount(1, $mail->messages());

        $sent = $mail->messages()[0]->getOriginalMessage();
        $this->assertSame(
            in_array($request, ['kyc', 'contact'], true) ? 'staff@example.test' : $user->email,
            $sent->getTo()[0]->getAddress()
        );
        $this->assertSame(match ($request) {
            'kyc' => __('emails.subjects.kyc_submitted', [], $locale) . ' - ' . $user->username,
            'key' => __('emails.subjects.api_key_created', [], $locale),
            'password' => __('emails.subjects.password_changed', [], $locale),
            'contact' => 'Question',
        }, $sent->getSubject());
    }
}
