<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Every place that would mint a customer token asks the gate first. Without a confirmed second
 * factor (or with a valid remembered device) the answer is today's `{token, user}`; otherwise it is a
 * challenge and NO token. 200 rather than 401: it is only reached after a correct password or a
 * verified Google token, so it tells a stranger nothing.
 */
class LoginGate
{
    public const VIA_PASSWORD = 'password';
    public const VIA_GOOGLE = 'google';
    public const VIA_VERIFY = 'verify';

    public function __construct(private StorefrontTwoFactor $twoFactor, private ChallengeStore $challenges)
    {
    }

    public function complete(User $user, string $via, Request $request): JsonResponse
    {
        if ($this->mustChallenge($user, $request)) {
            return response()->json([
                'two_factor_required' => true,
                'challenge' => $this->challenges->open($user->id, $via, ClientIp::of($request)),
                'methods' => ['totp', 'recovery'],
            ], 200);
        }

        return $this->tokenResponse($user, $via);
    }

    public function mustChallenge(User $user, Request $request): bool
    {
        if (!$this->twoFactor->isEnabled($user)) {
            return false;
        }

        return !$this->twoFactor->devices()->isValid($user->id, $request->input('device_token'));
    }

    /** The exact response each mint site always returned. */
    public function tokenResponse(User $user, string $via, array $extra = []): JsonResponse
    {
        if ($via === self::VIA_PASSWORD) {
            $token = $user->createToken('api-token')->plainTextToken;
            $user->loadRecentActivity()->loadMissing(['user_types']); // one level only: the tier's price list is not the customer's to download
        } elseif ($via === self::VIA_VERIFY) {
            $token = $user->createToken('api-token')->plainTextToken;
        } else {
            $token = $user->createToken('auth_token')->plainTextToken;
        }

        return response()->json(['token' => $token, 'user' => $user] + $extra, 200);
    }
}
