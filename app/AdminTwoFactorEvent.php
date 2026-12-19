<?php

namespace App;

use App\Support\ClientIp;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail of admin two-factor events. Never holds a code or a secret. */
class AdminTwoFactorEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'admin_two_factor_events';
    protected $guarded = [];
    protected $casts = ['meta' => 'array'];

    public static function record(Admin|int $admin, string $event, ?Admin $actor = null, string $actorType = 'self', array $meta = []): self
    {
        $id = $admin instanceof Admin ? $admin->id : $admin;
        $email = $admin instanceof Admin ? $admin->email : Admin::find($id)?->email;
        $request = app()->bound('request') ? request() : null;

        return static::create([
            'admin_id' => $id,
            'admin_email' => $email,
            'actor_admin_id' => $actor?->id,
            'actor_type' => $actorType,
            'event' => $event,
            'ip' => $request && $request->ip() ? ClientIp::of($request) : null,
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'meta' => $meta ?: null,
        ]);
    }
}
