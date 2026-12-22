<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactor\StorefrontTwoFactor;
use App\Services\TwoFactor\TwoFactorNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Staff reset of a customer's two-factor, for someone who lost both their phone and their
 * recovery codes. Reached under /users/{id}/two-factor, so the Users page's permissions apply
 * (read for the page, edit for the PUT). It shows status only, never a secret. A reset turns
 * two-factor off, ends every session, forgets remembered browsers and mails the owner.
 */
class UserTwoFactorController extends Controller
{
    public function show($id, StorefrontTwoFactor $twoFactor)
    {
        $user = User::findOrFail($id);
        $row = $twoFactor->find($user);

        return view('cms::pages/users/two-factor', [
            'user' => $user,
            'enabled' => (bool) $row,
            'since' => $row?->confirmed_at,
            'codesLeft' => $row ? count($row->recoveryHashes()) : 0,
            'devices' => $twoFactor->devices()->count($user->id),
        ]);
    }

    public function reset(Request $request, $id, StorefrontTwoFactor $twoFactor, TwoFactorNotifier $notifier)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $user = User::findOrFail($id);

        if (!$twoFactor->isEnabled($user)) {
            return back()->withErrors(['reason' => 'Two-factor is not on for this customer.']);
        }

        DB::transaction(function () use ($user, $twoFactor) {
            $twoFactor->disable($user);
            $user->tokens()->delete();
        });

        Log::notice('Customer two-factor reset by staff', [
            'user_id' => $user->id,
            'admin_id' => $request->get('admin')['id'] ?? null,
            'reason' => $data['reason'],
        ]);
        $notifier->resetByStaff($user);

        return redirect(url(config('hellotree.cms_route_prefix') . '/users/' . $user->id . '/two-factor'))
            ->with('success', 'Two-factor was reset and the customer was told by email.');
    }
}
