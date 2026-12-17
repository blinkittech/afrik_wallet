<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BitcoinPayout extends Model
{
    public const STATUS_PENDING_2FA = 'pending_2fa';
    public const STATUS_COMPLIANCE_REVIEW = 'compliance_review';
    public const STATUS_AUTHORIZED = 'authorized';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_BROADCAST_UNKNOWN = 'broadcast_unknown';
    public const STATUS_BROADCAST = 'broadcast';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'wallet_id',
        'reference',
        'idempotency_key',
        'network',
        'recipient_address',
        'amount_sats',
        'fee_sats',
        'total_debit_sats',
        'fee_rate_sat_vbyte',
        'estimated_vbytes',
        'status',
        'challenge_expires_at',
        'challenge_attempts',
        'authorized_at',
        'authorized_totp_time_step',
        'reserved_at',
        'reservation_released_at',
        'signed_transaction_hex',
        'transaction_prepared_at',
        'broadcast_attempted_at',
        'broadcast_at',
        'confirmed_at',
        'confirmations',
        'txid',
        'failure_reason',
        'metadata',
        'ledger_posted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'fee_sats' => 'integer',
            'total_debit_sats' => 'integer',
            'fee_rate_sat_vbyte' => 'decimal:8',
            'estimated_vbytes' => 'integer',
            'challenge_attempts' => 'integer',
            'authorized_totp_time_step' => 'integer',
            'confirmations' => 'integer',
            'metadata' => 'array',
            'signed_transaction_hex' => 'encrypted',
            'challenge_expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'reserved_at' => 'datetime',
            'reservation_released_at' => 'datetime',
            'transaction_prepared_at' => 'datetime',
            'broadcast_attempted_at' => 'datetime',
            'broadcast_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'ledger_posted_at' => 'datetime',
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

    /**
     * Payouts that still consume part of a user's available balance.
     *
     * A broadcast or confirmed payout stops reserving funds only after
     * its corresponding ledger journal has been posted.
     */
    public function scopeReservingBalance(Builder $query): Builder
    {
        return $query
            ->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('ledger_posted_at')
            ->whereIn('status', [
                self::STATUS_AUTHORIZED,
                self::STATUS_QUEUED,
                self::STATUS_BROADCAST_UNKNOWN,
                self::STATUS_BROADCAST,
                self::STATUS_CONFIRMED,
            ]);
    }

    public function hasActiveReservation(): bool
    {
        return $this->reserved_at !== null
            && $this->reservation_released_at === null
            && $this->ledger_posted_at === null
            && in_array($this->status, [
                self::STATUS_AUTHORIZED,
                self::STATUS_QUEUED,
                self::STATUS_BROADCAST_UNKNOWN,
                self::STATUS_BROADCAST,
                self::STATUS_CONFIRMED,
            ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_CONFIRMED,
            self::STATUS_FAILED,
            self::STATUS_EXPIRED,
            self::STATUS_CANCELLED,
        ], true);
    }
}
