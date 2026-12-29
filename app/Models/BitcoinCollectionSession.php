<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BitcoinCollectionSession extends Model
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
        'uuid', 'owner_user_id', 'developer_app_id', 'developer_api_key_id', 'collection_link_id', 'wallet_id',
        'wallet_address_id', 'network', 'source', 'reference', 'description',
        'currency', 'requested_amount_minor', 'fee_amount_minor',
        'total_amount_minor', 'currency_exponent', 'fiat_rate_milli',
        'fiat_rate_source', 'fiat_rate_retrieved_at', 'btc_price_retrieved_at', 'btc_usd_rate', 'requested_amount_sats', 'fee_amount_sats',
        'total_amount_sats', 'fee_rate_bps', 'status', 'idempotency_key',
        'request_hash', 'expires_at', 'first_payment_detected_at',
        'completed_at', 'expired_at', 'fee_settled_at', 'reviewed_at', 'reviewed_by', 'review_note',
    ];

    protected function casts(): array
    {
        return [
            'requested_amount_minor' => 'integer',
            'fee_amount_minor' => 'integer',
            'total_amount_minor' => 'integer',
            'currency_exponent' => 'integer',
            'fiat_rate_milli' => 'integer',
            'btc_usd_rate' => 'decimal:8',
            'fiat_rate_retrieved_at' => 'datetime',
            'btc_price_retrieved_at' => 'datetime',
            'requested_amount_sats' => 'integer',
            'fee_amount_sats' => 'integer',
            'total_amount_sats' => 'integer',
            'fee_rate_bps' => 'integer',
            'expires_at' => 'datetime',
            'first_payment_detected_at' => 'datetime',
            'completed_at' => 'datetime',
            'expired_at' => 'datetime',
            'fee_settled_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id', 'uuid');
    }

    public function developerApp(): BelongsTo
    {
        return $this->belongsTo(DeveloperApp::class);
    }

    public function collectionLink(): BelongsTo
    {
        return $this->belongsTo(BitcoinCollectionLink::class, 'collection_link_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function walletAddress(): BelongsTo
    {
        return $this->belongsTo(WalletAddress::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'uuid');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(BitcoinTransaction::class, 'wallet_address_id', 'wallet_address_id');
    }
}
