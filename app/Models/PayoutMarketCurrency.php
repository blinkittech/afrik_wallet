<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayoutMarketCurrency extends Model
{
    protected $fillable = ['payout_market_id', 'currency_code', 'currency_name', 'minor_unit_exponent', 'enabled', 'adapter_identifier', 'payout_rail', 'recipient_schema', 'minimum_payout_minor', 'maximum_payout_minor', 'routing_priority'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'recipient_schema' => 'array', 'minor_unit_exponent' => 'integer', 'routing_priority' => 'integer'];
    }

    public function market(): BelongsTo { return $this->belongsTo(PayoutMarket::class, 'payout_market_id'); }
    public function rates(): HasMany { return $this->hasMany(PayoutCurrencyRate::class); }
}
