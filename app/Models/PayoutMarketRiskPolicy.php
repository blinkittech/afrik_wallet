<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutMarketRiskPolicy extends Model
{
    protected $fillable = [
        'country_code', 'currency_code', 'manual_review_threshold_minor',
        'max_transactions_per_hour', 'max_amount_per_hour', 'enabled',
        'updated_by', 'change_reason',
    ];

    protected function casts(): array
    {
        return [
            'manual_review_threshold_minor' => 'integer',
            'max_transactions_per_hour' => 'integer',
            'max_amount_per_hour' => 'integer',
            'enabled' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'uuid');
    }
}
