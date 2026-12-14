<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeveloperPaymentRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DETECTED = 'detected';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_UNDERPAID = 'underpaid';
    public const STATUS_OVERPAID = 'overpaid';
    public const STATUS_REVIEW_REQUIRED = 'review_required';

    protected $fillable = [
        'uuid',
        'developer_account_id',
        'developer_app_id',
        'user_id',
        'wallet_id',
        'wallet_address_id',
        'network',
        'amount_sats',
        'reference',
        'description',
        'status',
        'idempotency_key',
        'request_hash',
        'expires_at',
        'first_payment_detected_at',
        'completed_at',
        'payment_received_at',
        'expired_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'expires_at' => 'datetime',
            'first_payment_detected_at' => 'datetime',
            'completed_at' => 'datetime',
            'payment_received_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function developerApp(): BelongsTo
    {
        return $this->belongsTo(DeveloperApp::class, 'developer_app_id');
    }

    public function developerAccount(): BelongsTo
    {
        return $this->belongsTo(DeveloperAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function walletAddress(): BelongsTo
    {
        return $this->belongsTo(WalletAddress::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(
            BitcoinTransaction::class,
            'wallet_address_id',
            'wallet_address_id'
        );
    }

    public function creditedDeposits(): HasMany
    {
        return $this->deposits()
            ->where('status', 'credited')
            ->whereNotNull('credited_at');
    }

    public function pendingDeposits(): HasMany
    {
        return $this->deposits()
            ->whereIn('status', [
                'detected',
                'confirming',
                'confirmed',
            ])
            ->whereNull('credited_at');
    }

    public function getCreditedAmountSatsAttribute(): int
    {
        return (int) $this->creditedDeposits()->sum('amount_sats');
    }

    public function getPendingAmountSatsAttribute(): int
    {
        return (int) $this->pendingDeposits()->sum('amount_sats');
    }

    public function scopeForDeveloper(
        Builder $query,
        int $developerAccountId
    ): Builder {
        return $query->where(
            'developer_account_id',
        'developer_app_id',
            $developerAccountId
        );
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->isPast();
    }
}