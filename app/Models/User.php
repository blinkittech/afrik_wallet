<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\BtcMobileMoneyPayout;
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
    'two_factor_secret',
    'two_factor_recovery_codes',
    'api_token_hash',
    'api_auth_challenge_hash',
    'api_token_expires_at',
    'api_token_last_used_at',
    'api_auth_challenge_expires_at',
    'api_auth_challenge_attempts',
    'two_factor_setup_secret',
])]
class User extends Authenticatable implements MustVerifyEmail
{
    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasUuids;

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