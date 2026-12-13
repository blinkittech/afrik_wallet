<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BtcMobileMoneyPayout extends Model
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
        'user_id', 'wallet_id', 'reference', 'idempotency_key', 'network', 'country_code', 'wallet_source',
        'operator', 'recipient_phone', 'amount_sats', 'btc_usd_cents',
        'usd_xaf_milli', 'xaf_per_btc', 'gross_xaf', 'provider_fee_xaf',
        'platform_fee_xaf', 'payout_xaf', 'btc_price_source', 'fx_rate_source',
        'rate_retrieved_at', 'quote_expires_at', 'status', 'challenge_expires_at',
        'challenge_attempts', 'authorized_totp_time_step', 'authorized_at',
        'reserved_at', 'reservation_released_at', 'submission_started_at',
        'provider', 'provider_reference', 'provider_status', 'provider_checked_at',
        'settled_at', 'ledger_posted_at', 'refunded_at', 'failure_reason', 'provider_response',
        'metadata', 'input_mode', 'requested_xaf', 'funding_source', 'funding_status',
        'payment_wallet_address_id', 'payment_bitcoin_transaction_id', 'received_amount_sats',
        'payment_expires_at', 'payment_credited_at', 'funding_failure_reason',
        'lightning_payment_hash', 'lightning_payment_request', 'lightning_amount_msat',
        'lightning_invoice_state', 'lightning_expires_at', 'lightning_settled_at',
        'lightning_failure_reason',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $payout): void {
            $immutable = [
                'user_id', 'wallet_id', 'reference', 'idempotency_key', 'network', 'country_code', 'wallet_source',
                'operator', 'recipient_phone', 'amount_sats', 'btc_usd_cents',
                'usd_xaf_milli', 'xaf_per_btc', 'gross_xaf', 'provider_fee_xaf',
                'platform_fee_xaf', 'payout_xaf', 'btc_price_source', 'fx_rate_source',
                'rate_retrieved_at', 'quote_expires_at', 'input_mode', 'requested_xaf', 'funding_source',
            ];

            if ($payout->isDirty($immutable)) {
                throw new \LogicException('An authorized BTC to Mobile Money quote is immutable.');
            }

            if ($payout->getOriginal('provider') !== null && $payout->isDirty('provider')) {
                throw new \LogicException('The provider assigned to a payout is immutable once dispatch has been claimed.');
            }

            foreach ([
                'payment_wallet_address_id',
                'payment_bitcoin_transaction_id',
                'received_amount_sats',
                'payment_credited_at',
                'lightning_payment_hash',
                'lightning_payment_request',
                'lightning_amount_msat',
                'lightning_expires_at',
            ] as $oneTimeField) {
                if ($payout->getOriginal($oneTimeField) !== null && $payout->isDirty($oneTimeField)) {
                    throw new \LogicException('External Bitcoin payment linkage is immutable once recorded.');
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'requested_xaf' => 'integer',
            'received_amount_sats' => 'integer',
            'btc_usd_cents' => 'integer',
            'usd_xaf_milli' => 'integer',
            'xaf_per_btc' => 'integer',
            'gross_xaf' => 'integer',
            'provider_fee_xaf' => 'integer',
            'platform_fee_xaf' => 'integer',
            'payout_xaf' => 'integer',
            'challenge_attempts' => 'integer',
            'authorized_totp_time_step' => 'integer',
            'provider_response' => 'array',
            'metadata' => 'array',
            'rate_retrieved_at' => 'datetime',
            'quote_expires_at' => 'datetime',
            'challenge_expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'reserved_at' => 'datetime',
            'reservation_released_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'provider_checked_at' => 'datetime',
            'settled_at' => 'datetime',
            'ledger_posted_at' => 'datetime',
            'refunded_at' => 'datetime',
            'payment_expires_at' => 'datetime',
            'payment_credited_at' => 'datetime',
            'lightning_amount_msat' => 'integer',
            'lightning_expires_at' => 'datetime',
            'lightning_settled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id', 'uuid'); }
    public function wallet(): BelongsTo { return $this->belongsTo(Wallet::class); }
    public function paymentAddress(): BelongsTo { return $this->belongsTo(WalletAddress::class, 'payment_wallet_address_id'); }
    public function paymentBitcoinTransaction(): BelongsTo { return $this->belongsTo(BitcoinTransaction::class, 'payment_bitcoin_transaction_id'); }

    public function scopeReservingBalance(Builder $query): Builder
    {
        return $query->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('ledger_posted_at')
            ->whereIn('status', [
                self::STATUS_PROCESSING,
                self::STATUS_PROVIDER_UNKNOWN,
            ]);
    }
}
