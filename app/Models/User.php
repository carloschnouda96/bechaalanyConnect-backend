<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /**
     * SoftDeletes must be on the AUTH model too, not just on App\User.
     *
     * Both classes map to `users`. If only the CMS-facing App\User soft-deleted,
     * a "deleted" account would still be found by Auth::attempt() and by Sanctum's
     * token resolution — i.e. deleting a user would hide them from the admin while
     * leaving them able to sign in and spend their balance. The global scope added
     * here is what actually locks them out.
     */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    // KYC verification statuses (verification_statuses table)
    const VERIFICATION_UNSUBMITTED = 1;
    const VERIFICATION_PENDING = 2;
    const VERIFICATION_APPROVED = 3;
    const VERIFICATION_REJECTED = 4;

    /** Most recent first and bounded: this ships on every profile read and login. */
    public const RECENT_ACTIVITY_LIMIT = 100;

    public function loadRecentActivity(): static
    {
        $this->setRelation('orders', $this->orders()->orderByDesc('id')->limit(self::RECENT_ACTIVITY_LIMIT)->get());
        $this->setRelation('credits', $this->credits()->orderByDesc('id')->limit(self::RECENT_ACTIVITY_LIMIT)->get());

        return $this;
    }

    /**
     * A handle, not free text. Other people see usernames, and a stranger's sign-up form can
     * supply one, so it cannot hold a sentence or a link.
     */
    const USERNAME_PATTERN = '/^[\pL\pN_-]{3,30}$/u';

    /**
     * The account whose stored email is exactly this address, ignoring ASCII case.
     *
     * users.email is utf8mb4_unicode_ci, which ignores accents, so a plain where() also
     * returns victim@example.com for victim@exämple.com. That is a different mailbox on
     * a domain anyone can register. Every lookup by a client-supplied email goes through
     * here, and mail goes to the stored address, never the one in the request.
     */
    public static function findByExactEmail(string $email): ?self
    {
        $email = strtolower(trim($email));
        $user = self::where('email', $email)->first();

        return $user && strtolower(trim($user->email)) === $email ? $user : null;
    }

    /**
     * A free handle built from a display name somebody else's system supplied (Google). The
     * name itself went into the UNIQUE username column: the second "Rami Khoury" got a 500 on
     * every try, and spaces or markup were stored that the site's own forms refuse.
     * Deleted accounts count as taken: the column's unique index sees them too.
     */
    public static function handleFrom(?string $name): string
    {
        $base = preg_replace('/[^\pL\pN_-]+/u', '', preg_replace('/\s+/u', '_', trim((string) $name)));
        $base = trim(mb_substr((string) $base, 0, 22), '_-');

        if (mb_strlen($base) < 3) {
            $base = 'user';
        }

        $handle = $base;
        for ($try = 0; $try < 20 && self::withTrashed()->where('username', $handle)->exists(); $try++) {
            $handle = $base . '_' . bin2hex(random_bytes(3));
        }

        return $handle;
    }

    const VERIFICATION_STATUS_SLUGS = [
        self::VERIFICATION_UNSUBMITTED => 'unsubmitted',
        self::VERIFICATION_PENDING => 'pending',
        self::VERIFICATION_APPROVED => 'approved',
        self::VERIFICATION_REJECTED => 'rejected',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'username',
        'email',
        'password',
        'country',
        'verification_token',
        'email_verified',
        'password_reset_token',
        'google_id',
        'account_verification_code',
        'country',
        'phone_number',
        'business_name',
        'business_location',
        'user_types_id',
        'credits_balance',
        'total_purchases',
        'received_amount',
        'id_front_image',
        'id_back_image',
        'selfie_image',
        'verification_statuses_id',
    ];

    /*
     | `public $with = ['orders', 'credits', 'user_types.priceVariations']` used to
     | live here. This is the model the auth guard resolves, so it ran on EVERY
     | authenticated request: resolving auth()->user() pulled the user's entire
     | unpaginated order history and entire credit-transfer history, and then
     | cascaded — Order eager-loads product_variation.product, Product eager-loads
     | subcategory.category, ProductsVariation eager-loads priceVariations. Four
     | levels of $with, growing without bound as a customer places more orders, on
     | requests that only needed the user's id.
     |
     | It also fired inside OrderController::saveOrder's DB::transaction while
     | holding a lockForUpdate row lock on that user, lengthening the window in
     | which concurrent orders block.
     |
     | The relations are still loaded explicitly where they are actually wanted:
     |   routes/api.php  /user/profile   → $request->user()->orders / ->credits
     |   SessionController::store        → loadMissing(...)
     |   SessionController::updateProfile→ loadMissing(...)
     */

    protected $appends = ['verification_status'];

    public function getVerificationStatusAttribute()
    {
        return self::VERIFICATION_STATUS_SLUGS[$this->verification_statuses_id] ?? 'unsubmitted';
    }

    public function orders()
    {
        // Without the tier table: it lists every user type's price for the variation, and this
        // relation ships on login, the profile and the profile update.
        return $this->hasMany('App\Order', 'users_id')
            ->with([
                'product_variation' => fn ($q) => $q->without('priceVariations'),
                'product_variation.translations',
                ...\App\Product::textRelations('product_variation.product.'),
            ])
            ->orderBy('created_at', 'desc');
    }

    public function credits()
    {
        return $this->hasMany('App\CreditsTransfer', 'users_id')->with(['credits_types'])->orderBy('created_at', 'desc');
    }

    public function user_types()
    {
        return $this->belongsTo('App\UserType');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Credential-equivalent: anyone holding these can complete a password reset
        // or an email verification for this account without knowing the password.
        // They were previously serialised by GET /api/user, GET /{locale}/user/profile
        // and by the login and register responses.
        'verification_token',
        'password_reset_token',
        'account_verification_code',
        'google_id',
        // KYC document paths. Not secret in themselves, but they point at government
        // ID scans and a selfie, so they stay server-side.
        'id_front_image',
        'id_back_image',
        'selfie_image',
        'cms_draft_flag',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'api_enabled' => 'boolean',
    ];
}
