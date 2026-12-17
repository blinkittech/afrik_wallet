<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\BtcMobileMoneyPayout;
use App\Models\AdminRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'name',
    'email',
    'password',
])]
#[Hidden([
    'password',
    'two_factor_secret',
    'two_factor_recovery_codes',
    'api_token_hash',
    'api_auth_challenge_hash',
    'api_token_expires_at',
    'api_token_last_used_at',
    'api_auth_challenge_expires_at',
    'api_auth_challenge_attempts',
    'two_factor_setup_secret',
    'account_status_changed_by',
    'account_status_reason',
])]
class User extends Authenticatable implements MustVerifyEmail
{
    public const ACCOUNT_ACTIVE = 'active';
    public const ACCOUNT_SUSPENDED = 'suspended';
    public const ACCOUNT_BLOCKED = 'blocked';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasUuids;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'account_status_changed_at' => 'datetime',
            'password' => 'hashed',
            'profile_completed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_enabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'api_token_expires_at' => 'datetime',
            'api_token_last_used_at' => 'datetime',
            'api_auth_challenge_expires_at' => 'datetime',
            'two_factor_setup_secret' => 'encrypted',
            'is_admin' => 'boolean',
        ];
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \App\Notifications\UserVerifyEmailNotification());
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\UserPasswordResetNotification($token));
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id', 'uuid');
    }

    public function kycProfile(): HasOne
    {
        return $this->hasOne(CustomerKycProfile::class, 'user_id', 'uuid');
    }

    public function hasCompletedProfile(): bool
    {
        return $this->profile_completed_at !== null;
    }

    public function isAccountActive(): bool
    {
        return ($this->account_status ?? self::ACCOUNT_ACTIVE) === self::ACCOUNT_ACTIVE;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_enabled_at !== null;
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class, 'user_id', 'uuid');
    }
    
    public function bitcoinTransactions(): HasMany
    {
        return $this->hasMany(BitcoinTransaction::class, 'user_id', 'uuid');
    }

    public function bitcoinPayouts()
    {
        return $this->hasMany(\App\Models\BitcoinPayout::class, 'user_id', 'uuid');
    }

    public function btcMobileMoneyPayouts(): HasMany
    {
        return $this->hasMany(BtcMobileMoneyPayout::class, 'user_id', 'uuid');
    }

    public function lightningPayments(): HasMany
    {
        return $this->hasMany(LightningPayment::class, 'user_id', 'uuid');
    }


    // Developer accounts
    public function developerAccount(): HasOne
    {
        return $this->hasOne(DeveloperAccount::class, 'user_id', 'uuid');
    }

    public function developerApiKeys(): HasMany
    {
        return $this->hasMany(DeveloperApiKey::class, 'user_id', 'uuid');
    }

    public function reviewedDeveloperApplications(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceApplication::class,
            'reviewed_by',
            'uuid'
        );
    }

    public function reviewedDeveloperDocuments(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceDocument::class,
            'reviewed_by',
            'uuid'
        );
    }

    public function uploadedDeveloperDocuments(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceDocument::class,
            'uploaded_by',
            'uuid'
        );
    }

    public function adminRoles(): BelongsToMany
    {
        return $this->belongsToMany(AdminRole::class, 'admin_user_role', 'user_uuid', 'role_id', 'uuid', 'id')
            ->withTimestamps();
    }

    public function hasAdminRole(string $slug): bool
    {
        return $this->adminRoles()->where('slug', $slug)->exists();
    }

    public function hasAdminPermission(string $permission): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        if (! $this->adminRoles()->exists()) {
            // Backward compatibility for legacy administrator identities.
            return AdminRole::query()
                ->where('slug', 'administrator')
                ->whereHas('permissions', fn ($query) => $query->where('slug', $permission))
                ->exists();
        }

        return $this->adminRoles()
            ->whereHas('permissions', fn ($query) => $query->where('slug', $permission))
            ->exists();
    }

    public function adminPermissionSlugs(): array
    {
        if (! $this->isAdmin()) {
            return [];
        }

        if (! $this->adminRoles()->exists()) {
            return AdminRole::query()->where('slug', 'administrator')
                ->with('permissions:id,slug')
                ->first()?->permissions->pluck('slug')->all() ?? [];
        }

        return $this->adminRoles()->with('permissions:id,slug')
            ->get()->flatMap(fn (AdminRole $role) => $role->permissions->pluck('slug'))
            ->unique()->values()->all();
    }

    public function hasDeveloperAccount(): bool
    {
        return $this->developerAccount()->exists();
    }

    public function hasActiveDeveloperAccount(): bool
    {
        return $this->developerAccount()
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->exists();
    }

    public function canUseLiveDeveloperApi(): bool
    {
        return $this->developerAccount()
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->where(
                'live_access_status',
                DeveloperAccount::LIVE_APPROVED
            )
            ->exists();
    }

}