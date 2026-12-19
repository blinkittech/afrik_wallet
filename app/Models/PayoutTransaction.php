<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provider-neutral representation of a BTC-to-local-fiat payout.
 *
 * The canonical record owns payout financial state. The nullable legacy
 * Mobile Money relation is retained only as a compatibility projection for
 * existing Cameroon customer history and adjacent legacy workflows.
 */
class PayoutTransaction extends Model
{
    public const STATUS_QUOTED = 'quoted';
    public const STATUS_PENDING_2FA = 'pending_2fa';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PROVIDER_UNKNOWN = 'provider_unknown';
    public const STATUS_SETTLED = 'settled';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_AMOUNT_MISMATCH = 'amount_mismatch';
    public const STATUS_FUNDING_REVIEW = 'funding_review';
    public const STATUS_COMPLIANCE_REVIEW = 'compliance_review';

    protected $fillable = [
        'legacy_btc_mobile_money_payout_id',
        'user_id', 'wallet_id', 'reference', 'idempotency_key', 'network',
        'country_code', 'currency_code', 'payout_rail', 'operator',
        'recipient_reference', 'recipient_details',
        'wallet_source', 'funding_source', 'funding_status', 'funding_metadata',
        'amount_sats', 'gross_amount_minor', 'recipient_amount_minor',
        'provider_fee_minor', 'platform_fee_minor', 'quote_snapshot',
        'rate_retrieved_at', 'quote_expires_at', 'status',
        'challenge_expires_at', 'challenge_attempts', 'authorized_totp_time_step',
        'authorized_at', 'reserved_at', 'reservation_released_at',
        'provider', 'provider_reference', 'provider_status', 'provider_environment',
        'provider_submission_claimed_at', 'provider_checked_at',
        'settled_at', 'ledger_posted_at', 'refunded_at',
        'failure_reason', 'provider_response', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'gross_amount_minor' => 'integer',
            'recipient_amount_minor' => 'integer',
            'provider_fee_minor' => 'integer',
            'platform_fee_minor' => 'integer',
            'recipient_details' => 'array',
            'funding_metadata' => 'array',
            'quote_snapshot' => 'array',
            'provider_response' => 'array',
            'metadata' => 'array',
            'challenge_attempts' => 'integer',
            'authorized_totp_time_step' => 'integer',
            'rate_retrieved_at' => 'datetime',
            'quote_expires_at' => 'datetime',
            'challenge_expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'reserved_at' => 'datetime',
            'reservation_released_at' => 'datetime',
            'provider_submission_claimed_at' => 'datetime',
            'provider_checked_at' => 'datetime',
            'settled_at' => 'datetime',
            'ledger_posted_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $transaction): void {
            $immutable = [
                'legacy_btc_mobile_money_payout_id', 'user_id', 'wallet_id',
                'reference', 'idempotency_key', 'network', 'country_code',
                'currency_code', 'payout_rail', 'operator', 'recipient_reference',
                'recipient_details', 'wallet_source', 'amount_sats',
                'gross_amount_minor', 'recipient_amount_minor', 'provider_fee_minor',
                'platform_fee_minor', 'quote_snapshot', 'rate_retrieved_at',
                'quote_expires_at',
            ];

            if ($transaction->isDirty($immutable)) {
                throw new \LogicException('An authorized payout transaction quote is immutable.');
            }

            if ($transaction->getOriginal('provider') !== null && $transaction->isDirty('provider')) {
                throw new \LogicException('The provider assigned to a payout transaction is immutable.');
            }

            if ($transaction->getOriginal('provider_environment') !== null && $transaction->isDirty('provider_environment')) {
                throw new \LogicException('The provider environment assigned to a payout transaction is immutable.');
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function limitReservation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PayoutLimitReservation::class, 'payout_transaction_id');
    }

    public function legacyMobileMoneyPayout(): BelongsTo
    {
        return $this->belongsTo(BtcMobileMoneyPayout::class, 'legacy_btc_mobile_money_payout_id');
    }

    public function scopeReservingBalance(Builder $query): Builder
    {
        return $query->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('ledger_posted_at')
            ->whereIn('status', [self::STATUS_PROCESSING, self::STATUS_PROVIDER_UNKNOWN]);
    }
}
