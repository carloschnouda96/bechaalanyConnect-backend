<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactor\ChallengeStore;
use App\Services\TwoFactor\LoginGate;
use App\Services\TwoFactor\StorefrontTwoFactor;
use App\Services\TwoFactor\TwoFactorNotifier;
use App\Services\TwoFactor\TwoFactorThrottle;
use App\Services\TwoFactor\VerificationResult;
use App\Support\ClientIp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;

/**
 * Second step of a sign-in: the first factor passed (LoginGate answered with a challenge), now
 * the authenticator or a recovery code. Wrong codes spend only the challenge's own five
 * attempts and the owner+source budget; they never touch the password-failure budget.
 */
class TwoFactorChallengeController extends Controller
{
    public function store(
        $locale,
        Request $request,
        ChallengeStore $challenges,
        StorefrontTwoFactor $twoFactor,
        TwoFactorThrottle $throttle,
        LoginGate $gate,
        TwoFactorNotifier $notifier,
    ) {
        $data = $request->validate([
            'challenge' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:32'],
            'remember_device' => ['nullable', 'boolean'],
        ]);

        try {
            $outcome = $challenges->oneAtATime($data['challenge'], function () use ($data, $request, $challenges, $twoFactor, $throttle, $notifier) {
                $context = $challenges->peek($data['challenge']);
                if (!$context) {
                    return response()->json(['message' => __('auth.two_factor_expired'), 'code' => 'two_factor_expired'], 401);
                }

                $owner = 'user:' . $context['user_id'];
                $source = ClientIp::of($request);
                if ($throttle->tooMany($owner, $source)) {
                    return response()->json(['message' => __('auth.two_factor_throttled'), 'code' => 'two_factor_throttled'], 429);
                }

                $user = User::find($context['user_id']);
                if (!$user || !$user->email_verified) {
                    $challenges->consume($data['challenge']);

                    return response()->json(['message' => __('auth.two_factor_expired'), 'code' => 'two_factor_expired'], 401);
                }

                $result = $twoFactor->verify($user, $data['code']);
                if (!$result->ok) {
                    $throttle->recordFailure($owner, $source, fn () => $notifier->manyFailures($user));
                    $left = $challenges->recordFailure($data['challenge']);
                    if ($left === 0) {
                        return response()->json(['message' => __('auth.two_factor_expired'), 'code' => 'two_factor_expired'], 401);
                    }

                    return response()->json(['message' => __('auth.two_factor_invalid'), 'code' => 'two_factor_invalid', 'attempts_left' => $left], 422);
                }

                return [$context, $user, $result];
            });
        } catch (LockTimeoutException $e) {
            return response()->json(['message' => __('auth.two_factor_throttled'), 'code' => 'two_factor_throttled'], 429);
        }
        if ($outcome instanceof \Symfony\Component\HttpFoundation\Response) {
            return $outcome;
        }
        [$context, $user, $result] = $outcome;
        $owner = 'user:' . $context['user_id'];
        $source = ClientIp::of($request);

        // Single use: a second tab finishing the same challenge loses here.
        if (!$challenges->consume($data['challenge'])) {
            return response()->json(['message' => __('auth.two_factor_expired'), 'code' => 'two_factor_expired'], 401);
        }
        $throttle->clear($owner, $source);

        $extra = [];
        if ($result->method === VerificationResult::RECOVERY) {
            $extra['recovery_codes_left'] = $result->recoveryCodesLeft;
            $notifier->recoveryUsed($user, $result->recoveryCodesLeft);
        }
        if (!empty($data['remember_device'])) {
            $extra['device_token'] = $twoFactor->devices()->issue($user->id, $request->userAgent(), (int) config('services.two_factor.remember_days', 30));
        }

        return $gate->tokenResponse($user, $context['via'] === LoginGate::VIA_GOOGLE ? LoginGate::VIA_GOOGLE : LoginGate::VIA_PASSWORD, $extra);
    }
}
