<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutLimitReservation extends Model
{
    public const STATUS_RESERVED = 'reserved';
    public const STATUS_CONSUMED = 'consumed';
    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'payout_id', 'payout_transaction_id', 'user_id', 'country_code', 'currency_code', 'amount_minor',
        'status', 'reserved_at', 'consumed_at', 'released_at', 'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'reserved_at' => 'datetime',
            'consumed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function payout(): BelongsTo { return $this->belongsTo(BtcMobileMoneyPayout::class, 'payout_id'); }
    public function payoutTransaction(): BelongsTo { return $this->belongsTo(PayoutTransaction::class, 'payout_transaction_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id', 'uuid'); }
}
