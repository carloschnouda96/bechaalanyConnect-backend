<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Services\Cms\AdminTwoFactorService;
use App\Services\TwoFactor\TwoFactorThrottle;
use App\Services\TwoFactor\VerificationResult;
use App\Support\ClientIp;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\Request;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;

/**
 * The CMS sign-in in two steps. Step 1 checks the password WITHOUT logging in (the vendor
 * `attempt()` completes the session in one call, so a second factor cannot follow it); a pending
 * state in the session records that the password passed. Step 2 is the authenticator or recovery
 * code, or a forced enrolment when the admin has none. Only then is the guard logged in.
 */
class AdminLoginController extends Controller
{
    public function __construct(private AdminTwoFactorService $service, private TwoFactorThrottle $throttle)
    {
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'string'], 'password' => ['required', 'string']]);
        $guard = Auth::guard('admin');
        $creds = ['email' => $data['email'], 'password' => $data['password']];

        // Timeboxed like attempt(), so an unknown address costs the same as a wrong password.
        if (! $guard->validate($creds)) {
            // validate() fires no Failed event; the many-sources signal listens for it.
            event(new Failed('admin', $guard->getLastAttempted(), $creds));

            return back()->withInput($request->only('email'))->with('error', 'Wrong credentials');
        }

        /** @var Admin $admin */
        $admin = $guard->getLastAttempted();

        if (! $this->service->isRequiredFor($admin)) {
            return $this->service->completeLogin($admin);
        }

        $request->session()->regenerate();
        $request->session()->put('admin_2fa_pending', [
            'admin_id' => $admin->id,
            'pw' => $guard->hashPasswordForCookie($admin->getAuthPassword()),
            'at' => now()->timestamp,
            // Names this sign-in for the attempt count, which lives in the cache: requests sent
            // together each load the same copy of the session, so a count kept here never grew.
            'id' => Str::random(40),
        ]);

        return redirect()->route($this->service->isEnrolled($admin) ? 'admin-2fa-challenge' : 'admin-2fa-enrol');
    }

    /** @return array{0: ?Admin, 1: ?\Illuminate\Http\RedirectResponse} */
    private function pending(Request $request): array
    {
        $p = $request->session()->get('admin_2fa_pending');
        $back = redirect(url(config('hellotree.cms_route_prefix') . '/login'));
        if (! is_array($p) || (now()->timestamp - ($p['at'] ?? 0)) > (int) config('admin_two_factor.pending_ttl')) {
            $request->session()->forget('admin_2fa_pending');

            return [null, $back->with('error', 'Your sign-in expired. Sign in again.')];
        }
        $admin = Admin::find($p['admin_id']);
        $guard = Auth::guard('admin');
        // The password changed since step 1: start again.
        if (! $admin || ! hash_equals($guard->hashPasswordForCookie($admin->getAuthPassword()), (string) $p['pw'])) {
            $request->session()->forget('admin_2fa_pending');

            return [null, $back->with('error', 'Your sign-in expired. Sign in again.')];
        }

        return [$admin, null];
    }

    public function showChallenge(Request $request)
    {
        [$admin, $redirect] = $this->pending($request);
        if ($redirect) {
            return $redirect;
        }
        if (! $this->service->isEnrolled($admin)) {
            return redirect()->route('admin-2fa-enrol');
        }

        return view('cms::pages/login/two-factor-challenge');
    }

    public function challenge(Request $request)
    {
        [$admin, $redirect] = $this->pending($request);
        if ($redirect) {
            return $redirect;
        }
        $request->validate(['code' => ['required', 'string', 'max:32']]);

        $owner = 'admin:' . $admin->id;
        $source = ClientIp::of($request);
        if ($this->throttle->tooMany($owner, $source)) {
            return back()->with('error', 'Too many wrong codes from this location. Try again in a few minutes.');
        }

        // One check at a time per sign-in, and the count is read inside the lock.
        $tries = 'admin-2fa-tries:' . hash('sha256', (string) ($request->session()->get('admin_2fa_pending.id') ?? 'admin-' . $admin->id));
        $max = (int) config('admin_two_factor.max_attempts_per_pending');
        $giveUp = function () use ($request) {
            $request->session()->forget('admin_2fa_pending');

            return redirect(url(config('hellotree.cms_route_prefix') . '/login'))->with('error', 'Too many wrong codes. Sign in again.');
        };

        try {
            $outcome = Cache::lock($tries . ':lock', 15)->block(10, function () use ($admin, $request, $tries, $max, $owner, $source) {
                if ((int) Cache::get($tries, 0) >= $max) {
                    return 'spent';
                }
                $result = $this->service->verify($admin, (string) $request->input('code'));
                if ($result->ok) {
                    Cache::forget($tries);

                    return $result;
                }
                $this->throttle->recordFailure($owner, $source, fn () => $this->service->notify($admin, 'admin-two-factor-failures'));
                $this->service->event($admin, 'challenge_failed');
                $count = (int) Cache::get($tries, 0) + 1;
                Cache::put($tries, $count, (int) config('admin_two_factor.pending_ttl') + 60);
                if ($count >= $max) {
                    $this->service->event($admin, 'pending_attempts_exhausted');

                    return 'spent';
                }

                return 'wrong';
            });
        } catch (LockTimeoutException $e) {
            return back()->with('error', 'Another code is being checked. Try again.');
        }

        if ($outcome === 'spent') {
            return $giveUp();
        }
        if ($outcome === 'wrong') {
            return back()->with('error', 'That code is not valid.');
        }
        $result = $outcome;

        $this->throttle->clear($owner, $source);
        if ($result->method === VerificationResult::RECOVERY) {
            $this->service->event($admin, 'recovery_code_used', null, 'self', ['left' => $result->recoveryCodesLeft]);
            $this->service->notify($admin, 'admin-two-factor-recovery-used', ['left' => $result->recoveryCodesLeft]);
        } else {
            $this->service->event($admin, 'challenge_passed');
        }

        // Stamped after a recovery code bumped the epoch, so this session survives its own change.
        return $this->service->completeLogin($admin);
    }

    public function showEnrol(Request $request)
    {
        [$admin, $redirect] = $this->pending($request);
        if ($redirect) {
            return $redirect;
        }
        if ($this->service->isEnrolled($admin)) {
            return redirect()->route('admin-2fa-challenge');
        }

        return view('cms::pages/login/two-factor-enrol', ['setup' => $this->service->beginSetup($admin), 'action' => url(config('hellotree.cms_route_prefix') . '/two-factor/enrol')]);
    }

    public function enrol(Request $request)
    {
        [$admin, $redirect] = $this->pending($request);
        if ($redirect) {
            return $redirect;
        }
        $request->validate(['code' => ['required', 'string', 'max:16']]);

        $owner = 'admin:' . $admin->id;
        $source = ClientIp::of($request);
        if ($this->throttle->tooMany($owner, $source)) {
            return back()->with('error', 'Too many wrong codes from this location. Try again in a few minutes.');
        }

        $codes = $this->service->confirm($admin, (string) $request->input('code'));
        if ($codes === null) {
            $this->throttle->recordFailure($owner, $source);

            return back()->with('error', 'That code is not valid. Check the clock on your phone and try again.');
        }

        $this->service->event($admin, 'enrolled');
        $this->service->notify($admin, 'admin-two-factor-enrolled');
        // Shown once; the admin continues into the CMS from there.
        $request->session()->put('admin_2fa_pending.enrolled', true);

        return view('cms::pages/login/two-factor-codes', ['codes' => $codes, 'action' => url(config('hellotree.cms_route_prefix') . '/two-factor/continue')]);
    }

    public function continue(Request $request)
    {
        [$admin, $redirect] = $this->pending($request);
        if ($redirect) {
            return $redirect;
        }
        // Only after the enrolment code was proven in this pending state.
        if (! $request->session()->get('admin_2fa_pending.enrolled') || ! $this->service->isEnrolled($admin)) {
            return redirect()->route('admin-2fa-enrol');
        }

        return $this->service->completeLogin($admin);
    }
}
