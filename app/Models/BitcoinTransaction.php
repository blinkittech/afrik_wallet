<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BitcoinTransaction extends Model
{
    protected $fillable = [
        'wallet_id',
        'wallet_address_id',
        'user_id',
        'network',
        'txid',
        'vout',
        'amount_sats',
        'confirmations',
        'block_hash',
        'block_height',
        'status',
        'detected_at',
        'confirmed_at',
        'credited_at',
        'last_seen_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_sats' => 'integer',
            'confirmations' => 'integer',
            'block_height' => 'integer',
            'detected_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'credited_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function walletAddress(): BelongsTo
    {
        return $this->belongsTo(WalletAddress::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function ledgerTransaction(): HasOne
    {
        return $this->hasOne(LedgerTransaction::class);
    }
}
