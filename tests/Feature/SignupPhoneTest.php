<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `users.phone_number` is a number column. A phone typed with spaces or dashes passed the form,
 * failed only when the account was written, and left the customer with a correct code and an
 * error page (QA BE-001). The profile form had the same hole, and two more (BE-002).
 */
class SignupPhoneTest extends TestCase
{
    private const PASSWORD = 'Registrant-Passw0rd';

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array', 'app.front_url' => 'https://front.test']);
    }

    private function register(string $email, mixed $phone)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.3.' . random_int(1, 250) . '.' . random_int(1, 250)])
            ->postJson('/api/register', [
                'username' => 'p' . Str::lower(Str::random(10)), 'email' => $email, 'country' => 'lebanon', 'phone' => $phone,
                'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ]);
    }

    private function address(): string
    {
        return 'phone' . Str::lower(Str::random(10)) . '@example.test';
    }

    private function pendingKey(string $email): string
    {
        return 'verify-email:pending:' . sha1($email);
    }

    private function finish(string $email, string $handle)
    {
        return $this->postJson('/api/verify-email', [
            'email' => $email, 'token' => $handle, 'code' => (string) Cache::get($this->pendingKey($email))['code'],
        ]);
    }

    private function customer(array $extra = []): User
    {
        $user = User::create($extra + [
            'username' => 'c' . Str::lower(Str::random(10)), 'email' => $this->address(), 'password' => bcrypt('x'),
            'email_verified' => 1, 'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    public static function lebaneseSpellings(): array
    {
        return [
            'spaces' => ['+961 3 123 456'],
            'dashes' => ['+961-3-123456'],
            'the operator zero kept' => ['+96103123456'],
            'zero and spaces' => ['+961 03 123 456'],
            '00 prefix' => ['009613123456'],
            'Arabic digits' => ['+٩٦١ ٣ ١٢٣ ٤٥٦'],
        ];
    }

    #[DataProvider('lebaneseSpellings')]
    public function test_a_phone_is_stored_as_one_number_however_it_is_typed(string $typed): void
    {
        $email = $this->address();
        $handle = $this->register($email, $typed)->assertStatus(201)->json('verification_token');

        $this->finish($email, $handle)->assertOk();

        $this->assertSame('9613123456', (string) User::where('email', $email)->firstOrFail()->phone_number);
    }

    public function test_other_countries_and_plain_numbers_are_left_as_typed(): void
    {
        $this->assertSame('447911123456', PhoneNumber::forAccount('+44 7911 123456'));
        $this->assertSame('96171123456', PhoneNumber::forAccount('+961 71 123 456'));
        $this->assertSame('71123456', PhoneNumber::forAccount('71 123 456'));
        $this->assertNull(PhoneNumber::forAccount(null));
        $this->assertNull(PhoneNumber::forAccount('+961'));
    }

    #[DataProvider('unusable')]
    public function test_a_phone_that_cannot_be_one_is_refused_before_any_mail(string $typed): void
    {
        Mail::shouldReceive('send')->never();
        $email = $this->address();

        $this->register($email, $typed)->assertStatus(422)
            ->assertJsonValidationErrors(['phone' => 'Enter a valid phone number']);

        $this->assertNull(Cache::get($this->pendingKey($email)));
    }

    public static function unusable(): array
    {
        return ['letters' => ['abc'], 'two digits' => ['12']];
    }

    public function test_an_empty_phone_is_still_allowed(): void
    {
        $email = $this->address();
        $handle = $this->register($email, '')->assertStatus(201)->json('verification_token');

        $this->finish($email, $handle)->assertOk();

        $this->assertNull(User::where('email', $email)->firstOrFail()->phone_number);
    }

    /** Forms wait 24 hours in the cache, so some were typed before this rule was deployed. */
    #[DataProvider('waitingPhones')]
    public function test_a_signup_already_waiting_with_a_raw_phone_can_finish(string $raw, ?string $stored): void
    {
        $email = $this->address();
        $handle = $this->register($email, '+9613123456')->json('verification_token');
        $pending = Cache::get($this->pendingKey($email));
        $pending['forms'][hash('sha256', $handle)]['phone'] = $raw;
        Cache::put($this->pendingKey($email), $pending, now()->addHour());

        $this->finish($email, $handle)->assertOk();

        $phone = User::where('email', $email)->firstOrFail()->phone_number;
        $this->assertSame($stored, $phone === null ? null : (string) $phone);
    }

    public static function waitingPhones(): array
    {
        return ['usable' => ['+961 3 123 456', '9613123456'], 'not usable' => ['call me', null]];
    }

    public function test_the_profile_stores_a_spaced_phone_and_refuses_an_unusable_one(): void
    {
        $user = $this->customer();

        $this->putProfile(['phone_number' => '+961 3 123 456'])->assertOk();
        $this->assertSame('9613123456', (string) $user->fresh()->phone_number);

        $this->putProfile(['phone_number' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['phone_number' => 'Enter a valid phone number']);
        $this->assertSame('9613123456', (string) $user->fresh()->phone_number);

        $this->putProfile(['phone_number' => ''])->assertOk();
        $this->assertNull($user->fresh()->phone_number);
    }

    public function test_the_profile_refuses_a_taken_username_and_a_country_too_long_to_store(): void
    {
        $other = User::create(['username' => 't' . Str::lower(Str::random(10)), 'email' => $this->address(), 'password' => bcrypt('x'), 'email_verified' => 1]);
        $gone = User::create(['username' => 'g' . Str::lower(Str::random(10)), 'email' => $this->address(), 'password' => bcrypt('x'), 'email_verified' => 1]);
        $gone->delete();
        $user = $this->customer();

        $this->putProfile(['username' => $other->username])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->putProfile(['username' => $gone->username])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->putProfile(['country' => str_repeat('a', 200)])->assertStatus(422)->assertJsonValidationErrors('country');
        $this->putProfile(['username' => $user->username, 'country' => 'lebanon'])->assertOk();
    }

    /** The form sends every field back, so an odd number from years ago must not block the rest. */
    public function test_an_old_short_phone_that_did_not_change_does_not_block_the_profile(): void
    {
        $user = $this->customer(['phone_number' => 12345]);

        $this->putProfile(['phone_number' => '12345', 'country' => 'syria'])->assertOk();

        $this->assertSame(['12345', 'syria'], [(string) $user->fresh()->phone_number, $user->fresh()->country]);
    }

    private function putProfile(array $data)
    {
        return $this->putJson('/api/en/user/update', $data);
    }
}
