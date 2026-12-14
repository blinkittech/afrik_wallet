<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeveloperMobileMoneyApiRequest extends Model
{
    protected $fillable = [
        'developer_account_id', 'developer_app_id', 'network', 'user_id', 'api_key_id', 'operation',
        'idempotency_hash', 'request_hash', 'reference', 'status',
        'btc_mobile_money_payout_id', 'failure_code', 'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(BtcMobileMoneyPayout::class, 'btc_mobile_money_payout_id');
    }
}
