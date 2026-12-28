<?php

namespace App\Http\Controllers;

use App\Services\TwoFactor\StorefrontTwoFactor;
use App\Services\TwoFactor\TwoFactorNotifier;
use App\Services\TwoFactor\TwoFactorThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * A customer turning their own second factor on and off. Every sensitive step re-confirms the
 * password, or a sign-in made in the last 10 minutes (a Google-created account has no password
 * it knows). Code failures here are counted per user: only the session holder can spend them.
 */
class TwoFactorSettingsController extends Controller
{
    private function reauthOk(Request $request): bool
    {
        $user = $request->user();
        if (is_string($request->input('current_password')) && $request->filled('current_password') && Hash::check($request->input('current_password'), (string) $user->password)) {
            return true;
        }
        // A sign-in made in the last 10 minutes counts only for an account that signs in with Google
        // (it has no password it knows). For a password account a stolen session could otherwise
        // turn on two-factor with its own phone and lock the owner out.
        if (blank($user->google_id)) {
            return false;
        }
        $token = $user->currentAccessToken();

        return $token && $token->created_at && $token->created_at->gt(now()->subMinutes(10));
    }

    private function refuseReauth()
    {
        return response()->json(['message' => __('auth.password_incorrect'), 'code' => 'reauth_required'], 403);
    }

    /** @return \Illuminate\Http\JsonResponse|null a refusal, or null when the code is right */
    private function checkCode(Request $request, StorefrontTwoFactor $twoFactor, TwoFactorThrottle $throttle)
    {
        $user = $request->user();
        $owner = 'user:' . $user->id . '|settings';
        if ($throttle->tooMany($owner, 'self')) {
            return response()->json(['message' => __('auth.two_factor_throttled'), 'code' => 'two_factor_throttled'], 429);
        }
        if (!$twoFactor->verify($user, (string) $request->input('code'))->ok) {
            $throttle->recordFailure($owner, 'self');

            return response()->json(['message' => __('auth.two_factor_invalid'), 'code' => 'two_factor_invalid'], 422);
        }
        $throttle->clear($owner, 'self');

        return null;
    }

    public function show($locale, Request $request, StorefrontTwoFactor $twoFactor)
    {
        $user = $request->user();
        $row = $twoFactor->find($user);

        return response()->json([
            'enabled' => (bool) $row,
            'confirmed_at' => $row?->confirmed_at,
            'recovery_codes_left' => $row ? count($row->recoveryHashes()) : 0,
            'remembered_devices' => $twoFactor->devices()->count($user->id),
        ]);
    }

    public function setup($locale, Request $request, StorefrontTwoFactor $twoFactor)
    {
        if (!$this->reauthOk($request)) {
            return $this->refuseReauth();
        }
        if ($twoFactor->isEnabled($request->user())) {
            return response()->json(['message' => __('auth.two_factor_already'), 'code' => 'two_factor_already'], 409);
        }

        return response()->json($twoFactor->beginSetup($request->user()));
    }

    public function confirm($locale, Request $request, StorefrontTwoFactor $twoFactor, TwoFactorThrottle $throttle, TwoFactorNotifier $notifier)
    {
        $request->validate(['code' => ['required', 'string', 'max:16']]);
        $user = $request->user();
        $owner = 'user:' . $user->id . '|settings';
        if ($throttle->tooMany($owner, 'self')) {
            return response()->json(['message' => __('auth.two_factor_throttled'), 'code' => 'two_factor_throttled'], 429);
        }

        $codes = $twoFactor->confirm($user, (string) $request->input('code'));
        if ($codes === null) {
            $throttle->recordFailure($owner, 'self');

            return response()->json(['message' => __('auth.two_factor_invalid'), 'code' => 'two_factor_invalid'], 422);
        }

        // Every other session was issued without a second factor: end them.
        $current = $user->currentAccessToken();
        $user->tokens()->when($current, fn ($q) => $q->where('id', '!=', $current->id))->delete();
        $notifier->enabled($user);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function regenerate($locale, Request $request, StorefrontTwoFactor $twoFactor, TwoFactorThrottle $throttle)
    {
        if (!$twoFactor->isEnabled($request->user())) {
            return response()->json(['code' => 'two_factor_not_enabled'], 409);
        }
        if (!$this->reauthOk($request)) {
            return $this->refuseReauth();
        }
        if ($refusal = $this->checkCode($request, $twoFactor, $throttle)) {
            return $refusal;
        }

        return response()->json(['recovery_codes' => $twoFactor->regenerateCodes($request->user())]);
    }

    public function disable($locale, Request $request, StorefrontTwoFactor $twoFactor, TwoFactorThrottle $throttle, TwoFactorNotifier $notifier)
    {
        if (!$twoFactor->isEnabled($request->user())) {
            return response()->json(['code' => 'two_factor_not_enabled'], 409);
        }
        if (!$this->reauthOk($request)) {
            return $this->refuseReauth();
        }
        if ($refusal = $this->checkCode($request, $twoFactor, $throttle)) {
            return $refusal;
        }

        $twoFactor->disable($request->user());
        $notifier->disabled($request->user());

        return response()->json(['message' => __('auth.two_factor_disabled')]);
    }

    public function forgetDevices($locale, Request $request, StorefrontTwoFactor $twoFactor)
    {
        $twoFactor->devices()->forgetAll($request->user()->id);

        return response()->json(['message' => 'ok']);
    }
}
