<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\GoogleIdTokenVerifier;
use App\Support\ExpiredTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * QA 2026-12, small account findings: Google sign-up with a taken or unusable display name
 * (ACC-003), Google sign-in for a deleted customer (ACC-004), the password rule on change
 * (ACC-015), its messages (ACC-018), and the token prune behind the HTTP cron (SUP-F09).
 */
class AccountEdgeCasesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function google(string $email, string $name, ?string $sub = null)
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($email, $name, $sub) {
            $mock->shouldReceive('verify')->andReturn(['sub' => $sub ?? 'sub-' . uniqid(), 'email' => $email, 'name' => $name]);
        });

        return $this->postJson('/api/auth/google-sync', ['id_token' => 'stubbed']);
    }

    private function customer(array $extra = []): User
    {
        return User::create($extra + [
            'username' => 'edge_' . uniqid(),
            'email' => 'edge_' . uniqid() . '@example.test',
            'password' => bcrypt('Original-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    public function test_two_people_with_the_same_google_name_can_both_sign_up(): void
    {
        $name = 'Rami Khoury ' . uniqid();
        $first = 'rk1_' . uniqid() . '@example.test';
        $second = 'rk2_' . uniqid() . '@example.test';

        $this->google($first, $name)->assertOk();
        $this->google($second, $name)->assertOk();

        $a = User::findByExactEmail($first);
        $b = User::findByExactEmail($second);
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertNotSame($a->username, $b->username);
    }

    public function test_a_google_name_is_stored_as_a_handle_the_site_itself_accepts(): void
    {
        foreach (['Jane <b>Doe</b> ' . uniqid(), 'جين دو ' . uniqid(), '!!', '', str_repeat('LongName', 12)] as $i => $name) {
            $email = "handle{$i}_" . uniqid() . '@example.test';
            $this->google($email, $name)->assertOk();

            $this->assertMatchesRegularExpression(User::USERNAME_PATTERN, User::findByExactEmail($email)->username, "from the Google name [$name]");
        }
    }

    public function test_google_sign_in_for_a_deleted_customer_is_refused_like_a_password_sign_in(): void
    {
        $gone = $this->customer(['google_id' => 'sub-gone-' . uniqid()]);
        $gone->delete();
        $before = User::withTrashed()->count();

        $byPassword = $this->postJson('/api/en/login', ['email' => $gone->email, 'password' => 'Original-Password1']);
        $byGoogleId = $this->google($gone->email, 'Gone', $gone->google_id);
        $byEmail = $this->google($gone->email, 'Gone', 'another-sub-' . uniqid());

        $byPassword->assertStatus(401);
        $byGoogleId->assertStatus(401)->assertJsonPath('message', $byPassword->json('message'));
        $byEmail->assertStatus(401);
        $this->assertSame($before, User::withTrashed()->count());
        $this->assertNull($byGoogleId->json('token'));
    }

    public function test_changing_a_password_needs_a_letter_and_a_number_like_signing_up(): void
    {
        Mail::fake();
        $user = $this->customer();
        $body = fn (string $new) => ['current_password' => 'Original-Password1', 'new_password' => $new, 'new_password_confirmation' => $new];

        $this->actingAs($user, 'sanctum')->putJson('/api/en/change-password', $body('aaaaaaaa'))->assertStatus(422);
        $this->actingAs($user, 'sanctum')->putJson('/api/en/change-password', $body('12345678'))->assertStatus(422);
        $this->actingAs($user, 'sanctum')->putJson('/api/en/change-password', $body('Better-Password2'))->assertOk();
    }

    public function test_a_refused_password_is_explained_in_a_sentence_in_both_languages(): void
    {
        Mail::fake();
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach (['aaaaaaaa', '12345678'] as $weak) {
                $errors = validator(['password' => $weak], ['password' => [\Illuminate\Validation\Rules\Password::min(8)->letters()->numbers()]])->errors()->all();
                $this->assertNotEmpty($errors);
                foreach ($errors as $message) {
                    $this->assertStringNotContainsString('validation.', $message, "$locale / $weak");
                }
            }
        }
        app()->setLocale('en');
    }

    public function test_expired_login_tokens_are_pruned_without_the_console_command(): void
    {
        $user = $this->customer();
        $old = $user->createToken('old')->accessToken;
        $recent = $user->createToken('recent')->accessToken;
        $minutes = (int) config('sanctum.expiration');
        $this->assertGreaterThan(0, $minutes, 'the storefront tokens expire');
        DB::table('personal_access_tokens')->where('id', $old->id)->update(['created_at' => now()->subMinutes($minutes)->subHours(25)]);
        DB::table('personal_access_tokens')->where('id', $recent->id)->update(['created_at' => now()->subMinutes($minutes)->subHours(2)]);

        $removed = ExpiredTokens::prune(24);

        $this->assertGreaterThanOrEqual(1, $removed);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $old->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $recent->id]);
    }
}
