<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BitcoinCollectionLink extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';

    protected $fillable = [
        'uuid', 'owner_user_id', 'network', 'currency', 'amount_minor',
        'currency_exponent', 'description', 'status', 'idempotency_key',
        'request_hash', 'disabled_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'currency_exponent' => 'integer',
            'disabled_at' => 'datetime',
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

    public function sessions(): HasMany
    {
        return $this->hasMany(BitcoinCollectionSession::class, 'collection_link_id');
    }
}
