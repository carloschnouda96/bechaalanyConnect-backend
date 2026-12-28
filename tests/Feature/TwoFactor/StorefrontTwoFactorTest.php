<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use App\Services\TwoFactor\ChallengeStore;
use App\Services\TwoFactor\RecoveryCodes;
use App\Services\TwoFactor\RememberedDevices;
use App\Services\TwoFactor\StorefrontTwoFactor;
use App\Services\TwoFactor\Totp;
use App\UserTwoFactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Task 13: optional customer two-factor, end to end over HTTP. */
class StorefrontTwoFactorTest extends TestCase
{
    private const PASSWORD = 'secret-Password1';

    protected function setUp(): void
    {
        parent::setUp();
        // The `auth` limiter (5/min per IP, shared by login and the challenge) is covered by its own tests.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function customer(): User
    {
        return User::create([
            'username' => 'tf_' . uniqid(),
            'email' => 'tf_' . uniqid() . '@example.test',
            'password' => bcrypt(self::PASSWORD),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    /** @return array{0: User, 1: string, 2: string[]} */
    private function enabled(): array
    {
        $user = $this->customer();
        $svc = app(StorefrontTwoFactor::class);
        $setup = $svc->beginSetup($user);
        $codes = $svc->confirm($user, app(Totp::class)->codeAt($setup['secret']));
        $this->assertNotNull($codes);

        return [$user, $setup['secret'], $codes];
    }

    private function login(User $user, array $extra = [])
    {
        return $this->postJson('/api/en/login', ['email' => $user->email, 'password' => self::PASSWORD] + $extra);
    }

    public function test_account_without_two_factor_logs_in_exactly_as_before(): void
    {
        $user = $this->customer();
        $res = $this->login($user)->assertOk();
        $this->assertNotEmpty($res->json('token'));
        $this->assertArrayHasKey('user', $res->json());
        $this->assertNull($res->json('two_factor_required'));
    }

    public function test_account_with_two_factor_gets_a_challenge_and_no_token(): void
    {
        [$user] = $this->enabled();
        $res = $this->login($user)->assertOk();
        $this->assertTrue($res->json('two_factor_required'));
        $this->assertStringStartsWith('tfc_', $res->json('challenge'));
        $this->assertNull($res->json('token'));
    }

    public function test_correct_code_finishes_the_challenge_once(): void
    {
        [$user, $secret] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');
        // The enrolment already used this time step; a replay of it is refused.
        $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => app(Totp::class)->codeAt($secret)])
            ->assertStatus(422)->assertJson(['code' => 'two_factor_invalid']);

        // Next time step.
        $this->travel(31)->seconds();
        $code = app(Totp::class)->codeAt($secret);
        $ok = $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => $code])->assertOk();
        $this->assertNotEmpty($ok->json('token'));

        // Single use.
        $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => $code])
            ->assertStatus(401)->assertJson(['code' => 'two_factor_expired']);
    }

    public function test_five_wrong_codes_kill_the_challenge(): void
    {
        [$user] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        }
        $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(401)->assertJson(['code' => 'two_factor_expired']);
    }

    /** Codes for one challenge are checked one at a time, so guesses sent together share one count. */
    public function test_a_code_is_not_checked_while_another_check_of_the_same_challenge_runs(): void
    {
        config(['services.two_factor.challenge_lock_wait' => 0]);
        [$user, $secret] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');
        $store = app(ChallengeStore::class);

        $lock = Cache::lock($store->lockName($challenge), 30);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(429);
        } finally {
            $lock->release();
        }

        $this->assertSame(0, $store->peek($challenge)['attempts'], 'a guess was checked while another check held the challenge');
    }

    public function test_a_wrong_code_does_not_give_the_challenge_more_time(): void
    {
        [$user, $secret] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');

        $this->travel(9)->minutes();
        $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        $this->travel(2)->minutes();

        $this->assertNull(app(ChallengeStore::class)->peek($challenge));
    }

    public function test_wrong_codes_never_spend_the_password_failure_budget(): void
    {
        [$user] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000']);
        }
        // The owner can still sign in with the right password.
        $this->login($user)->assertOk()->assertJson(['two_factor_required' => true]);
    }

    public function test_recovery_code_works_once(): void
    {
        [$user, , $codes] = $this->enabled();
        $c1 = $this->login($user)->json('challenge');
        $res = $this->postJson('/api/en/two-factor/challenge', ['challenge' => $c1, 'code' => strtoupper($codes[0])])->assertOk();
        $this->assertNotEmpty($res->json('token'));
        $this->assertSame(7, $res->json('recovery_codes_left'));

        $c2 = $this->login($user)->json('challenge');
        $this->postJson('/api/en/two-factor/challenge', ['challenge' => $c2, 'code' => $codes[0]])->assertStatus(422);
    }

    public function test_remembered_device_skips_the_challenge_for_its_owner_only(): void
    {
        [$user, $secret] = $this->enabled();
        $challenge = $this->login($user)->json('challenge');
        $this->travel(31)->seconds();
        $res = $this->postJson('/api/en/two-factor/challenge', ['challenge' => $challenge, 'code' => app(Totp::class)->codeAt($secret), 'remember_device' => true])->assertOk();
        $device = $res->json('device_token');
        $this->assertNotEmpty($device);

        $this->login($user, ['device_token' => $device])->assertOk()->assertJsonMissing(['two_factor_required' => true]);

        // Another account with two-factor is still challenged with that token.
        [$other] = $this->enabled();
        $this->login($other, ['device_token' => $device])->assertJson(['two_factor_required' => true]);
    }

    public function test_secret_and_recovery_codes_are_encrypted_at_rest(): void
    {
        [$user, $secret, $codes] = $this->enabled();
        $raw = DB::table('user_two_factor')->where('user_id', $user->id)->first();
        $this->assertStringNotContainsString($secret, $raw->secret);
        $this->assertStringNotContainsString($codes[0], (string) $raw->recovery_codes);
        $this->assertStringNotContainsString(hash('sha256', str_replace('-', '', $codes[0])), (string) $raw->recovery_codes);
    }

    public function test_setup_needs_reauth_and_enabling_signs_out_other_sessions(): void
    {
        $user = $this->customer();
        $other = $user->createToken('other')->plainTextToken;
        $old = $user->createToken('old');
        $old->accessToken->forceFill(['created_at' => now()->subHour()])->save();
        $this->withToken($old->plainTextToken);

        // Stale session and no password: refused.
        $this->postJson('/api/en/user/two-factor/setup')->assertStatus(403)->assertJson(['code' => 'reauth_required']);

        $setup = $this->postJson('/api/en/user/two-factor/setup', ['current_password' => self::PASSWORD])->assertOk();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup->json('qr'));

        $this->postJson('/api/en/user/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $codes = $this->postJson('/api/en/user/two-factor/confirm', ['code' => app(Totp::class)->codeAt($setup->json('secret'))])->assertOk();
        $this->assertCount(8, $codes->json('recovery_codes'));
        $this->assertSame(1, $user->tokens()->count(), 'only the current session survives');
    }

    public function test_disable_needs_password_and_a_code(): void
    {
        [$user, $secret, $codes] = $this->enabled();
        $session = $user->createToken('s');
        $session->accessToken->forceFill(['created_at' => now()->subHour()])->save();
        $this->withToken($session->plainTextToken);

        $this->deleteJson('/api/en/user/two-factor', ['code' => $codes[0]])->assertStatus(403);
        $this->deleteJson('/api/en/user/two-factor', ['current_password' => self::PASSWORD, 'code' => '000000'])->assertStatus(422);
        $this->deleteJson('/api/en/user/two-factor', ['current_password' => self::PASSWORD, 'code' => $codes[0]])->assertOk();
        $this->assertFalse(app(StorefrontTwoFactor::class)->isEnabled($user));
    }

    public function test_password_reset_mints_no_token_for_a_two_factor_account(): void
    {
        [$user] = $this->enabled();
        $raw = (string) (now()->timestamp + 3600) . '-' . str_repeat('a', 40);
        $user->forceFill(['password_reset_token' => hash('sha256', $raw)])->save();

        $res = $this->postJson('/api/en/reset-password', ['email' => $user->email, 'token' => $raw, 'password' => 'New-Password123', 'password_confirmation' => 'New-Password123']);
        $res->assertOk();
        $this->assertTrue($res->json('two_factor_required'));
        $this->assertNull($res->json('token'));
    }

    public function test_staff_reset_turns_it_off_and_revokes_sessions(): void
    {
        [$user] = $this->enabled();
        $user->createToken('s');
        $admin = new \Hellotreedigital\Cms\Models\Admin();
        $admin->forceFill(['name' => 'Staff', 'email' => 'staff_' . uniqid() . '@example.test', 'password' => bcrypt('x-Password-1'), 'admin_role_id' => null])->save();
        $admin = \Hellotreedigital\Cms\Models\Admin::find($admin->id);
        $prefix = config('hellotree.cms_route_prefix');
        $this->actingAs($admin, 'admin')
            ->withSession(['admin_2fa_stamp' => app(\App\Services\Cms\AdminTwoFactorService::class)->stamp($admin)])
            ->put("/{$prefix}/users/{$user->id}/two-factor", ['reason' => 'Verified by phone call'])
            ->assertRedirect();
        $this->assertFalse(app(StorefrontTwoFactor::class)->isEnabled($user));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_core_pieces(): void
    {
        $totp = app(Totp::class);
        $secret = $totp->generateSecret();
        $this->assertSame(32, strlen($secret));
        $code = $totp->codeAt($secret);
        $step = $totp->verifyAt($secret, $code, null);
        $this->assertNotNull($step);
        $this->assertNull($totp->verifyAt($secret, $code, $step), 'a replayed step is refused');
        $this->assertNull($totp->verifyAt($secret, 'abcdef', null));

        $rc = app(RecoveryCodes::class);
        $gen = $rc->generate();
        $this->assertCount(8, $gen['plain']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $gen['plain'][0]);
        $this->assertSame($gen['hashes'][0], $rc->match(strtoupper($gen['plain'][0]), $gen['hashes']));
        $this->assertNull($rc->match('zzzzz-zzzzz', $gen['hashes']));

        $store = app(ChallengeStore::class);
        $t = $store->open(1, 'password', '1.1.1.1');
        $this->assertNotNull($store->consume($t));
        $this->assertNull($store->consume($t));

        $devices = new RememberedDevices();
        $u = $this->customer();
        $tok = $devices->issue($u->id, 'ua', 1);
        $this->assertTrue($devices->isValid($u->id, $tok));
        $this->assertFalse($devices->isValid($u->id + 1, $tok));
        $this->travel(2)->days();
        $this->assertFalse($devices->isValid($u->id, $tok));
        $this->assertSame(1, $devices->pruneExpired());
    }
}
