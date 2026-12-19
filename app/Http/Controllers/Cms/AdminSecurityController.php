<?php

namespace App\Http\Controllers\Cms;

use App\AdminTwoFactor;
use App\AdminTwoFactorEvent;
use App\Http\Controllers\Controller;
use App\Services\Cms\AdminTwoFactorService;
use App\Services\TwoFactor\TwoFactorThrottle;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Super admins only (page `admin-security` is hidden, so a role admin has no permission on it, and
 * every action also checks the role). Lists every admin including the super admins the vendor list
 * hides, and resets the second factor of a locked-out admin.
 */
class AdminSecurityController extends Controller
{
    public function __construct(private AdminTwoFactorService $service, private TwoFactorThrottle $throttle)
    {
    }

    private function actor(): Admin
    {
        $actor = Auth::guard('admin')->user();
        abort_unless($actor && $actor->admin_role_id === null, 403);

        return $actor;
    }

    public function index(Request $request)
    {
        $this->actor();
        $rows = Admin::orderBy('id')->get()->map(function (Admin $a) {
            $tf = AdminTwoFactor::where('admin_id', $a->id)->whereNotNull('confirmed_at')->first();

            return [
                'id' => $a->id,
                'name' => $a->name,
                'email' => $a->email,
                'super' => $a->admin_role_id === null,
                'enrolled' => (bool) $tf,
                'since' => $tf?->confirmed_at,
                'left' => $tf ? count($tf->recoveryHashes()) : 0,
            ];
        });
        $events = AdminTwoFactorEvent::when($request->integer('admin'), fn ($q, $id) => $q->where('admin_id', $id))
            ->latest('id')->limit(200)->get();

        return view('cms::pages/admin-security/index', ['admins' => $rows, 'events' => $events, 'enforced' => $this->service->enforced()]);
    }

    public function reset(Request $request, $id)
    {
        $actor = $this->actor();
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'code' => ['required', 'string', 'max:16']]);
        $target = Admin::findOrFail($id);

        if ($target->id === $actor->id) {
            return back()->with('error', 'Use your own profile for your own two-factor.');
        }
        // The actor proves their own second factor, so a stolen super-admin session cannot strip another admin's.
        if (! $this->service->isEnrolled($actor)) {
            return back()->with('error', 'Enrol your own two-factor first.');
        }
        $owner = 'admin:' . $actor->id . '|reset';
        if ($this->throttle->tooMany($owner, 'self')) {
            return back()->with('error', 'Too many wrong codes. Try again in a few minutes.');
        }
        $result = $this->service->verify($actor, $data['code']);
        if (! $result->ok || $result->method !== 'totp') {
            $this->throttle->recordFailure($owner, 'self');

            return back()->with('error', 'Enter a current code from your own authenticator app.');
        }
        $this->throttle->clear($owner, 'self');
        // Using a code recorded its step only; our own session is unaffected.

        $this->service->disable($target);
        $this->service->event($target, 'reset_by_admin', $actor, 'admin', ['reason' => $data['reason']]);
        $this->service->notify($target, 'admin-two-factor-reset');

        return redirect(url(config('hellotree.cms_route_prefix') . '/admin-security'))
            ->with('success', $target->email . ' will set up two-factor again at their next sign-in.');
    }
}
