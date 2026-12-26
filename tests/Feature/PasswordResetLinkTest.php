<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sign-up accepts these addresses, so the emailed link has to carry them whole. */
class PasswordResetLinkTest extends TestCase
{
    /** @return array<int, array{string}> */
    public static function addresses(): array
    {
        return [['plain'], ['a+b'], ['a#b'], ['a?b'], ['a/b'], ['a%41'], ['a%']];
    }

    #[DataProvider('addresses')]
    public function test_the_link_carries_the_whole_address(string $local): void
    {
        $email = $local . uniqid() . '@example.test';
        User::create([
            'username' => 'reset_' . uniqid(),
            'email' => $email,
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $mail = Mail::mailer()->getSymfonyTransport();
        $mail->flush();

        $this->postJson('/api/en/forgot-password', ['email' => $email])->assertOk();

        $this->assertCount(1, $mail->messages());
        preg_match('/href="([^"]+)"/', $mail->messages()[0]->getOriginalMessage()->getHtmlBody(), $link);
        $parts = explode('/', trim(parse_url(html_entity_decode($link[1]), PHP_URL_PATH), '/'));

        $this->assertCount(4, $parts);
        $this->assertSame($email, rawurldecode($parts[2]));
        $this->assertMatchesRegularExpression('/^\d+-[0-9a-f]{32}$/', $parts[3]);
    }
}
