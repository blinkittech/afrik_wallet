<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayoutMarket extends Model
{
    protected $fillable = ['country_code', 'country_name', 'enabled', 'default_adapter', 'metadata', 'changed_by', 'change_reason'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'metadata' => 'array'];
    }

    public function currencies(): HasMany
    {
        return $this->hasMany(PayoutMarketCurrency::class);
    }
}
