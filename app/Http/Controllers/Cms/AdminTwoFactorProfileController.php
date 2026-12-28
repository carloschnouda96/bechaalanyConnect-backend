<?php

namespace App\Http\Controllers\Cms;

use App\AdminTwoFactorEvent;
use App\Http\Controllers\Controller;
use App\Services\Cms\AdminTwoFactorService;
use App\Services\TwoFactor\TwoFactorThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/** An admin's own second factor: status, voluntary enrolment (when not enforced), new recovery codes. */
class AdminTwoFactorProfileController extends Controller
{
    public function __construct(private AdminTwoFactorService $service, private TwoFactorThrottle $throttle)
    {
    }

    public function show()
    {
        $admin = Auth::guard('admin')->user();
        $row = $this->service->find($admin);

        return view('cms::pages/profile/two-factor', [
            'enrolled' => (bool) $row,
            'since' => $row?->confirmed_at,
            'left' => $row ? count($row->recoveryHashes()) : 0,
            'enabled' => $this->service->enabled(),
            'setup' => (! $row && $this->service->enabled()) ? $this->service->beginSetup($admin) : null,
            'events' => AdminTwoFactorEvent::where('admin_id', $admin->id)->latest('id')->limit(10)->get(),
            'codes' => session('two_factor_codes'),
        ]);
    }

    public function enrol(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        $request->validate(['code' => ['required', 'string', 'max:16'], 'current_password' => ['required', 'string']]);
        if ($this->service->isEnrolled($admin)) {
            return back()->with('error', 'Two-factor is already on.');
        }
        // An open session is not enough: whoever enrols a phone here owns the account's sign-in.
        if (! Hash::check((string) $request->input('current_password'), $admin->getAuthPassword())) {
            return back()->with('error', 'Your current password is not correct.');
        }
        $codes = $this->service->confirm($admin, (string) $request->input('code'));
        if ($codes === null) {
            return back()->with('error', 'That code is not valid.');
        }
        $this->service->event($admin, 'enrolled');
        $this->service->notify($admin, 'admin-two-factor-enrolled');
        $this->service->restampCurrentSession($admin);

        return redirect()->route('admin-2fa-profile')->with('two_factor_codes', $codes);
    }

    public function regenerate(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        $request->validate(['code' => ['required', 'string', 'max:32']]);
        $owner = 'admin:' . $admin->id . '|profile';
        if ($this->throttle->tooMany($owner, 'self')) {
            return back()->with('error', 'Too many wrong codes. Try again in a few minutes.');
        }
        // A current authenticator code, so a stolen session cannot mint new recovery codes.
        $result = $this->service->verifyAuthenticator($admin, (string) $request->input('code'));
        if (! $result->ok) {
            $this->throttle->recordFailure($owner, 'self');

            return back()->with('error', 'Enter a current code from your authenticator app.');
        }
        $this->throttle->clear($owner, 'self');
        $codes = $this->service->regenerate($admin);
        $this->service->event($admin, 'recovery_codes_regenerated');
        $this->service->restampCurrentSession($admin);

        return redirect()->route('admin-2fa-profile')->with('two_factor_codes', $codes);
    }
}
