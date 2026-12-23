<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\Roles;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmail
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable;
    use InteractsWithAppAuthentication;
    use InteractsWithAppAuthenticationRecovery;

    /**
     * Mass-assignable attributes.
     *
     * Everything that decides what an account is ALLOWED to do is deliberately
     * absent: role, status, is_active, is_verified_expert, kyc_status, the two
     * verification timestamps, and password. Those are set through
     * User::provision() or forceFill() at a small number of audited call sites.
     *
     * Before this, all of them were fillable. Nothing exploited it — every
     * controller validated a whitelist first — but a single future
     * `$user->update($request->all())` would have been privilege escalation,
     * account unbanning and verification bypass in one line. Keeping them out
     * of $fillable means that line cannot do damage even if someone writes it.
     */
    protected $fillable = [
        'tenant_id',
        'uuid',
        'phone',
        'email',
        'pending_email',
        'pending_email_requested_at',
        'name',
        'avatar',
        'kyc_documents',
        'device_fingerprint',
        'passkey_id',
        'last_active_at',
        'preferred_language',
        'expert_title',
        'store_name',
        'store_location',
        'business_license',
        'store_description',
    ];

    /**
     * Attributes that grant capability, and are never mass-assignable.
     *
     * Listed explicitly so the boundary is documented in one place rather than
     * inferred from what is missing above.
     *
     * @var array<int, string>
     */
    public const PRIVILEGED_ATTRIBUTES = [
        'role',
        'status',
        'is_active',
        'is_verified_expert',
        'kyc_status',
        'email_verified_at',
        'phone_verified_at',
        'password',
    ];

    /** profile_flag of an account made from a chat, with no address of its own yet. */
    public const UNVERIFIED_EMAIL = 'unverified_email';

    /**
     * Never serialised. Several endpoints return a related User whole (the
     * buyer on a seller's order, for one), so the default has to be safe:
     * kyc_documents holds the national ID number. An admin screen that needs
     * it asks with makeVisible().
     */
    protected $hidden = [
        'password',
        'remember_token',
        'kyc_documents',
        'device_fingerprint',
        'passkey_id',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
    ];

    protected $casts = [
        'phone_verified_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'pending_email_requested_at' => 'datetime',
        'last_active_at' => 'datetime',
        'kyc_submitted_at' => 'datetime',
        'kyc_verified_at' => 'datetime',
        'kyc_documents' => 'array',
        'is_active' => 'boolean',
        'is_verified_expert' => 'boolean',
    ];

    /**
     * Verification and reset mails are localised to the farmer's chosen
     * language; Laravel's stock English notifications are never used.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * A staged email change proves ownership of users.pending_email, not of
     * the address currently on the account.
     */
    public function sendPendingEmailVerificationNotification(): void
    {
        if (! $this->pending_email) {
            return;
        }

        $this->notify(new VerifyEmailNotification($this->pending_email));
    }

    /**
     * Create a user including attributes that are not mass-assignable.
     *
     * The only sanctioned way to set a role, a status or a verification
     * timestamp at creation time. Use it where the caller has already
     * established authority — registration deciding a self-selected role, an
     * admin creating staff, a verified social identity — and never with
     * unvalidated request input.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function provision(array $attributes): self
    {
        $user = new self;
        $user->forceFill($attributes);
        $user->save();

        return $user;
    }

    /**
     * Update attributes that are not mass-assignable, and persist.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function setPrivileged(array $attributes): bool
    {
        return $this->forceFill($attributes)->save();
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });

        // Suspending someone has to end the sessions they already hold, or the
        // suspension only takes effect when their token happens to expire.
        static::updating(function (self $user) {
            if ($user->profile_flag === self::UNVERIFIED_EMAIL && $user->email && $user->email_verified_at) {
                $user->profile_flag = null;
            }
        });

        static::updated(function (self $user) {
            if ($user->wasChanged(['status', 'is_active']) && ! $user->isUsable()) {
                $user->tokens()->delete();
            }
        });
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'buyer_id');
    }

    public function sales()
    {
        return $this->hasMany(Order::class, 'seller_id');
    }

    public function isAgrodealer(): bool
    {
        return $this->role === 'agrodealer';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin' || $this->role === 'superadmin' || $this->hasRole('admin') || $this->hasRole('superadmin');
    }

    /** Whether this account may sign in or act at all. */
    public function isUsable(): bool
    {
        return $this->status === 'active' && $this->is_active !== false;
    }

    /**
     * Staff who must prove a second factor before using admin powers.
     *
     * Superadmins always: the panel forces them to enrol, and the API must not
     * be a way round that. Admins once they have enrolled.
     */
    public function requiresSecondFactor(): bool
    {
        return $this->isAdmin()
            && ($this->role === Roles::SUPERADMIN || filled($this->getAppAuthenticationSecret()));
    }

    /**
     * Issue an API token.
     *
     * Every sign-in path goes through here. Where a second factor is due and
     * was not given, the token works as an ordinary user's and AdminMiddleware
     * turns it away.
     */
    public function issueAccessToken(string $name, bool $secondFactorPassed = false): string
    {
        $abilities = $this->requiresSecondFactor() && ! $secondFactorPassed ? ['app'] : ['*'];

        return $this->createToken($name, $abilities)->plainTextToken;
    }

    /** Only a superadmin may create, change or remove another staff account. */
    public function canManageAccount(self $target): bool
    {
        return $this->role === Roles::SUPERADMIN || ($this->isAdmin() && ! $target->isAdmin());
    }

    public function canGrantRole(string $role): bool
    {
        return $this->role === Roles::SUPERADMIN
            || ($this->isAdmin() && ! in_array($role, [Roles::ADMIN, Roles::SUPERADMIN], true));
    }

    /**
     * Nobody may change their own permissions, a staff member's without being
     * superadmin, or hand out a permission they do not hold.
     *
     * @param  array<int, string>  $permissions
     */
    public function authorizePermissionGrant(self $target, array $permissions): void
    {
        if ($this->role === Roles::SUPERADMIN) {
            return;
        }

        $own = $this->getAllPermissions()->pluck('name')->all();

        abort_unless(
            $this->canManageAccount($target) && array_diff($permissions, $own) === [],
            403,
            'You cannot grant these permissions.'
        );
    }

    /**
     * Filament panel. The role column is the gate. A Spatie role alone does
     * not admit someone, and admin is not the same thing as superadmin.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($this->role, ['admin', 'superadmin'], true)
            && $this->isUsable();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email ?: ($this->phone ?: $this->uuid);
    }

    /**
     * Someone the platform has checked. Not the role: agronomist and
     * veterinary can be chosen by anyone at registration, and an unchecked
     * "expert answer" about a pesticide is dangerous.
     */
    public function isExpert(): bool
    {
        return (bool) $this->is_verified_expert;
    }
}
