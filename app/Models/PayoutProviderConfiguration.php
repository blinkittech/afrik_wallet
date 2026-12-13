<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutProviderConfiguration extends Model
{
    protected $fillable = [
        'identifier', 'enabled', 'is_default', 'countries', 'currencies', 'operators',
        'settings', 'changed_by', 'change_reason',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'is_default' => 'boolean',
            'countries' => 'array',
            'currencies' => 'array',
            'operators' => 'array',
            // Reserved for provider-specific non-code settings. Secrets are encrypted at rest.
            'settings' => 'encrypted:array',
        ];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by', 'uuid');
    }
}
