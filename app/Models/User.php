<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\BtcMobileMoneyPayout;
use App\Notifications\CustomerPasswordResetNotification;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'email',
    'password',
])]
#[Hidden([
    'password',
    'remember_token',
    'two_factor_secret',
    'two_factor_recovery_codes',
])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasUuids;

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'profile_completed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_enabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'is_admin' => 'boolean',
        ];
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \App\Notifications\CustomerVerifyEmailNotification());
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new CustomerPasswordResetNotification($token));
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function hasCompletedProfile(): bool
    {
        return $this->profile_completed_at !== null;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_enabled_at !== null;
    }

    public function customerAccessTokens(): HasMany
    {
        return $this->hasMany(CustomerAccessToken::class, 'user_id', 'uuid');
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class);
    }

    public function bitcoinTransactions(): HasMany
    {
        return $this->hasMany(BitcoinTransaction::class);
    }

    public function bitcoinPayouts(): HasMany
    {
        return $this->hasMany(BitcoinPayout::class);
    }

    public function btcMobileMoneyPayouts(): HasMany
    {
        return $this->hasMany(BtcMobileMoneyPayout::class);
    }

    public function lightningPayments(): HasMany
    {
        return $this->hasMany(LightningPayment::class);
    }

    public function developerAccount(): HasOne
    {
        return $this->hasOne(DeveloperAccount::class, 'user_id', 'uuid');
    }

    public function developerApiKeys(): HasMany
    {
        return $this->hasMany(DeveloperApiKey::class);
    }

    public function reviewedDeveloperApplications(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceApplication::class,
            'reviewed_by'
        );
    }

    public function reviewedDeveloperDocuments(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceDocument::class,
            'reviewed_by'
        );
    }

    public function uploadedDeveloperDocuments(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceDocument::class,
            'uploaded_by'
        );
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