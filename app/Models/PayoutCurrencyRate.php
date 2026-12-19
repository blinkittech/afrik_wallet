<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutCurrencyRate extends Model
{
    protected $fillable = ['payout_market_currency_id', 'rate_milli', 'transaction_charge_bps', 'fixed_charge_minor', 'enabled', 'effective_at', 'changed_by', 'change_reason'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'effective_at' => 'immutable_datetime', 'rate_milli' => 'integer', 'transaction_charge_bps' => 'integer', 'fixed_charge_minor' => 'integer'];
    }

    public function marketCurrency(): BelongsTo { return $this->belongsTo(PayoutMarketCurrency::class, 'payout_market_currency_id'); }
}
