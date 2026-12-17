<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutRiskAssessment extends Model
{
    public const STATUS_PENDING = 'pending_review';
    public const STATUS_CLEARED = 'cleared';
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'payout_id', 'payout_transaction_id', 'bitcoin_payout_id', 'lightning_payment_id', 'user_id', 'country_code', 'currency_code', 'amount_minor', 'risk_score',
        'decision', 'status', 'reasons', 'reviewed_by', 'reviewed_at', 'review_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'risk_score' => 'integer',
            'reasons' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(BtcMobileMoneyPayout::class, 'payout_id');
    }

    public function payoutTransaction(): BelongsTo
    {
        return $this->belongsTo(PayoutTransaction::class, 'payout_transaction_id');
    }

    public function bitcoinPayout(): BelongsTo
    {
        return $this->belongsTo(BitcoinPayout::class, 'bitcoin_payout_id');
    }

    public function lightningPayment(): BelongsTo
    {
        return $this->belongsTo(LightningPayment::class, 'lightning_payment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'uuid');
    }
}
