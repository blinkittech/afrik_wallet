<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CountryPayoutCompliancePolicy extends Model
{
    protected $fillable = [
        'country_code', 'kyc_required', 'unverified_single_limit_xaf',
        'unverified_daily_limit_xaf', 'unverified_monthly_limit_xaf',
        'updated_by', 'change_reason',
    ];

    protected function casts(): array
    {
        return [
            'kyc_required' => 'boolean',
            'unverified_single_limit_xaf' => 'integer',
            'unverified_daily_limit_xaf' => 'integer',
            'unverified_monthly_limit_xaf' => 'integer',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'uuid');
    }
}
