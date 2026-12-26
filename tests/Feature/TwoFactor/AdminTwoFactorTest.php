<?php

namespace Tests\Feature\TwoFactor;

use App\AdminTwoFactorEvent;
use App\Services\Cms\AdminTwoFactorService;
use App\Services\TwoFactor\Totp;
use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Task 14: the two-step CMS sign-in, forced enrolment, stamps and the super-admin reset. */
class AdminTwoFactorTest extends TestCase
{
    private const PASSWORD = 'Admin-Password-1';

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = config('hellotree.cms_route_prefix');
        config(['admin_two_factor.enabled' => true, 'admin_two_factor.enforced' => true]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function admin(bool $super = true): Admin
    {
        $role = null;
        if (! $super) {
            $r = new AdminRole();
            $r->forceFill(['title' => 'tf_role_' . uniqid()])->save();
            $role = $r->id;
        }

        $admin = new Admin();
        $admin->forceFill([
            'name' => 'TF Admin',
            'email' => 'tfadmin_' . uniqid() . '@example.test',
            'password' => Hash::make(self::PASSWORD),
            'admin_role_id' => $role,
        ])->save();

        return $admin;
    }

    private function service(): AdminTwoFactorService
    {
        return app(AdminTwoFactorService::class);
    }

    private function enrol(Admin $admin): string
    {
        $setup = $this->service()->beginSetup($admin);
        $this->assertNotNull($this->service()->confirm($admin, app(Totp::class)->codeAt($setup['secret'])));

        return $setup['secret'];
    }

    private function password(Admin $a)
    {
        return $this->post("/{$this->prefix}/login", ['email' => $a->email, 'password' => self::PASSWORD]);
    }

    public function test_password_alone_opens_no_session_when_enrolled(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);

        $this->password($admin)->assertRedirect(route('admin-2fa-challenge'));
        $this->assertGuest('admin');
    }

    public function test_correct_code_opens_the_session(): void
    {
        $admin = $this->admin();
        $secret = $this->enrol($admin);
        $this->password($admin);

        $this->travel(31)->seconds();
        $this->post("/{$this->prefix}/two-factor/challenge", ['code' => app(Totp::class)->codeAt($secret)])
            ->assertRedirect();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->get("/{$this->prefix}/home")->assertOk();
    }

    public function test_wrong_codes_end_the_pending_sign_in(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);
        $this->password($admin);

        for ($i = 0; $i < 5; $i++) {
            $this->post("/{$this->prefix}/two-factor/challenge", ['code' => '000000']);
        }
        $this->assertGuest('admin');
        $this->get("/{$this->prefix}/two-factor/challenge")->assertRedirect();
        $this->assertSame(5, AdminTwoFactorEvent::where('admin_id', $admin->id)->where('event', 'challenge_failed')->count());
        $this->assertSame(1, AdminTwoFactorEvent::where('admin_id', $admin->id)->where('event', 'pending_attempts_exhausted')->count());
    }

    public function test_unenrolled_admin_is_sent_to_forced_enrolment_and_gets_no_session(): void
    {
        $admin = $this->admin();
        $this->password($admin)->assertRedirect(route('admin-2fa-enrol'));
        $this->assertGuest('admin');

        $page = $this->get("/{$this->prefix}/two-factor/enrol")->assertOk();
        $secret = \App\AdminTwoFactor::where('admin_id', $admin->id)->first()->secret;
        $this->post("/{$this->prefix}/two-factor/enrol", ['code' => '000000'])->assertRedirect();
        $this->assertFalse($this->service()->isEnrolled($admin));

        $res = $this->post("/{$this->prefix}/two-factor/enrol", ['code' => app(Totp::class)->codeAt($secret)])->assertOk();
        $this->assertGuest('admin');
        $this->post("/{$this->prefix}/two-factor/continue")->assertRedirect();
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_wrong_password_is_the_old_error_and_second_step_is_unreachable(): void
    {
        $admin = $this->admin();
        $this->post("/{$this->prefix}/login", ['email' => $admin->email, 'password' => 'nope'])->assertSessionHas('error', 'Wrong credentials');
        $this->get("/{$this->prefix}/two-factor/challenge")->assertRedirect();
        $this->post("/{$this->prefix}/two-factor/enrol", ['code' => '123456'])->assertRedirect();
        $this->assertGuest('admin');
    }

    public function test_a_session_without_the_stamp_is_ended_and_a_reset_ends_other_sessions(): void
    {
        $admin = $this->admin();
        $secret = $this->enrol($admin);

        // A login that bypassed the controller has no stamp.
        $guard = \Illuminate\Support\Facades\Auth::guard('admin');
        $this->withSession([$guard->getName() => $admin->id, 'password_hash_admin' => $guard->hashPasswordForCookie($admin->getAuthPassword())])
            ->get("/{$this->prefix}/home");
        $this->assertGuest('admin');

        // A proper session, then its second factor is reset: it ends.
        $this->app['auth']->forgetGuards();
        $this->password($admin);
        $this->travel(31)->seconds();
        $this->post("/{$this->prefix}/two-factor/challenge", ['code' => app(Totp::class)->codeAt($secret)]);
        $this->get("/{$this->prefix}/home")->assertOk();

        $this->service()->disable($admin);
        $this->get("/{$this->prefix}/home");
        $this->assertGuest('admin');
    }

    public function test_kill_switch_restores_password_only_login(): void
    {
        config(['admin_two_factor.enabled' => false]);
        $admin = $this->admin();
        $this->password($admin)->assertRedirect();
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_recovery_code_logs_in_once_and_ends_other_sessions(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);
        $codes = $this->service()->regenerate($admin);
        $this->password($admin);
        $this->post("/{$this->prefix}/two-factor/challenge", ['code' => $codes[0]])->assertRedirect();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->get("/{$this->prefix}/home")->assertOk();
        $this->assertSame(1, AdminTwoFactorEvent::where('admin_id', $admin->id)->where('event', 'recovery_code_used')->count());

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->password($admin);
        $this->post("/{$this->prefix}/two-factor/challenge", ['code' => $codes[0]]);
        $this->assertGuest('admin');
    }

    public function test_role_admin_cannot_open_admin_security_and_super_admin_reset_needs_own_code(): void
    {
        $role = $this->admin(false);
        $this->enrol($role);
        $this->actingAs($role, 'admin')->withSession(['admin_2fa_stamp' => $this->service()->stamp($role)])
            ->get("/{$this->prefix}/admin-security")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $actor = $this->admin();
        $actorSecret = $this->enrol($actor);
        $target = $this->admin();
        $this->enrol($target);
        $session = ['admin_2fa_stamp' => $this->service()->stamp($actor)];

        $this->actingAs($actor, 'admin')->withSession($session)
            ->put("/{$this->prefix}/admin-security/{$target->id}/reset-two-factor", ['reason' => 'lost phone', 'code' => '000000']);
        $this->assertTrue($this->service()->isEnrolled($target), 'wrong own code: no reset');

        $this->travel(31)->seconds();
        $this->put("/{$this->prefix}/admin-security/{$target->id}/reset-two-factor", ['reason' => 'lost phone', 'code' => app(Totp::class)->codeAt($actorSecret)]);
        $this->assertFalse($this->service()->isEnrolled($target));
        $this->assertSame(1, AdminTwoFactorEvent::where('admin_id', $target->id)->where('event', 'reset_by_admin')->count());
    }

    public function test_secret_is_encrypted_at_rest_and_cli_reset_works(): void
    {
        $admin = $this->admin();
        $secret = $this->enrol($admin);
        $raw = \DB::table('admin_two_factor')->where('admin_id', $admin->id)->value('secret');
        $this->assertStringNotContainsString($secret, $raw);

        $this->artisan('cms:2fa-reset', ['email' => $admin->email, '--force' => true, '--reason' => 'test'])->assertSuccessful();
        $this->assertFalse($this->service()->isEnrolled($admin));
        $this->assertSame(1, AdminTwoFactorEvent::where('admin_id', $admin->id)->where('event', 'reset_by_cli')->count());
    }

    /**
     * Guesses sent at the same moment each start from the same copy of the session, so a count
     * kept there never passed 1. Modelled here by replaying the first session on every request.
     */
    public function test_guesses_sent_together_cannot_pass_the_cap_of_five(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);
        $this->password($admin);
        $atStart = ['admin_2fa_pending' => session('admin_2fa_pending')];

        for ($i = 0; $i < 12; $i++) {
            $this->withSession($atStart)->post("/{$this->prefix}/two-factor/challenge", ['code' => '000000']);
        }

        $this->assertSame(5, AdminTwoFactorEvent::where('admin_id', $admin->id)->where('event', 'challenge_failed')->count(), 'more than five codes were checked for one sign-in');
    }

    public function test_a_recovery_code_typed_in_the_reset_form_is_not_used_up(): void
    {
        $actor = $this->admin();
        $this->enrol($actor);
        $codes = $this->service()->regenerate($actor);
        $target = $this->admin();
        $this->enrol($target);
        $actor = Admin::find($actor->id);

        $this->actingAs($actor, 'admin')->withSession(['admin_2fa_stamp' => $this->service()->stamp($actor)])
            ->put("/{$this->prefix}/admin-security/{$target->id}/reset-two-factor", ['reason' => 'lost phone', 'code' => $codes[0]]);

        $this->assertTrue($this->service()->isEnrolled($target), 'a recovery code must not reset another admin');
        $this->assertCount(count($codes), $this->service()->find($actor)->recoveryHashes(), 'the recovery code was spent on a refused form');
        $this->get("/{$this->prefix}/home")->assertOk();
        $this->assertAuthenticatedAs($actor, 'admin');
    }

    public function test_a_recovery_code_cannot_mint_new_recovery_codes_and_is_not_used_up(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);
        $codes = $this->service()->regenerate($admin);
        $admin = Admin::find($admin->id);
        $before = $this->service()->find($admin)->recoveryHashes();

        $this->actingAs($admin, 'admin')->withSession(['admin_2fa_stamp' => $this->service()->stamp($admin)])
            ->put("/{$this->prefix}/profile/two-factor/recovery-codes", ['code' => $codes[0]]);

        $this->assertSame($before, $this->service()->find($admin)->recoveryHashes());
    }

    /** Voluntary 2FA: an open password-only session could enrol a phone of its own and lock the owner out. */
    public function test_enrolling_from_the_profile_needs_the_current_password(): void
    {
        config(['admin_two_factor.enforced' => false]);
        $admin = $this->admin();
        $this->password($admin);
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->get("/{$this->prefix}/profile/two-factor")->assertOk();
        $secret = \App\AdminTwoFactor::where('admin_id', $admin->id)->first()->secret;
        $url = "/{$this->prefix}/profile/two-factor/enrol";

        $this->put($url, ['code' => app(Totp::class)->codeAt($secret)]);
        $this->assertFalse($this->service()->isEnrolled($admin), 'enrolled with no password');

        $this->put($url, ['code' => app(Totp::class)->codeAt($secret), 'current_password' => 'not-the-password']);
        $this->assertFalse($this->service()->isEnrolled($admin), 'enrolled with a wrong password');

        $this->put($url, ['code' => app(Totp::class)->codeAt($secret), 'current_password' => self::PASSWORD]);
        $this->assertTrue($this->service()->isEnrolled($admin));
    }

    /** With the switch off no second factor was given, so the session must not survive the switch coming back. */
    public function test_a_session_opened_while_the_switch_was_off_ends_when_it_is_back_on(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);

        config(['admin_two_factor.enabled' => false]);
        $this->password($admin)->assertRedirect();
        $this->get("/{$this->prefix}/home")->assertOk();

        config(['admin_two_factor.enabled' => true]);
        $this->get("/{$this->prefix}/home")->assertRedirect();
        $this->assertGuest('admin');
    }

    public function test_profile_and_security_pages_render(): void
    {
        $admin = $this->admin();
        $this->enrol($admin);
        $admin = Admin::find($admin->id);
        $this->actingAs($admin, 'admin')->withSession(['admin_2fa_stamp' => $this->service()->stamp($admin)]);
        $this->get("/{$this->prefix}/profile/two-factor")->assertOk()->assertSee('Two-factor authentication');
        $this->get("/{$this->prefix}/admin-security")->assertOk()->assertSee('Two-factor by admin');
    }
}
