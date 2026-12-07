<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerTransaction extends Model
{
    protected $fillable = [
        'reference',
        'type',
        'asset',
        'network',
        'description',
        'metadata',
        'posted_at',
        'bitcoin_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function bitcoinTransaction(): BelongsTo
    {
        return $this->belongsTo(BitcoinTransaction::class);
    }
}
