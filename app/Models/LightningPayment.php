<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LightningPayment extends Model
{
    public const DIRECTION_INCOMING = 'incoming';
    public const DIRECTION_OUTGOING = 'outgoing';

    public const STATUS_CREATING = 'creating';
    public const STATUS_PENDING = 'pending';
    public const STATUS_PENDING_2FA = 'pending_2fa';
    public const STATUS_COMPLIANCE_REVIEW = 'compliance_review';
    public const STATUS_IN_FLIGHT = 'in_flight';
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id', 'wallet_id', 'reference', 'idempotency_key', 'network', 'direction', 'payment_hash',
        'payment_request', 'amount_sats', 'amount_msat', 'fee_limit_sats', 'fee_sats',
        'total_debit_sats', 'status', 'expires_at', 'authorized_at', 'reserved_at',
        'reservation_released_at', 'settled_at', 'ledger_posted_at',
        'challenge_expires_at', 'authorized_totp_time_step', 'failure_reason', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'amount_msat' => 'integer',
            'fee_limit_sats' => 'integer',
            'fee_sats' => 'integer',
            'total_debit_sats' => 'integer',
            'authorized_totp_time_step' => 'integer',
            'metadata' => 'array',
            'expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'reserved_at' => 'datetime',
            'reservation_released_at' => 'datetime',
            'settled_at' => 'datetime',
            'ledger_posted_at' => 'datetime',
            'challenge_expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function scopeReservingBalance(Builder $query): Builder
    {
        return $query->where('direction', self::DIRECTION_OUTGOING)
            ->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('ledger_posted_at')
            ->whereIn('status', [
                self::STATUS_IN_FLIGHT,
                self::STATUS_UNKNOWN,
                self::STATUS_SUCCEEDED,
            ]);
    }
}
