<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BtcMobileMoneyPayout;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    protected $fillable = [
        'user_id',
        'asset',
        'network',
        'status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(WalletAddress::class);
    }

    public function activeAddress(): HasMany
    {
        return $this->addresses()
            ->where('status', 'active');
    }

    public function bitcoinTransactions(): HasMany
    {
        return $this->hasMany(BitcoinTransaction::class);
    }

    public function bitcoinPayouts()
    {
        return $this->hasMany(\App\Models\BitcoinPayout::class);
    }

    public function btcMobileMoneyPayouts(): HasMany
    {
        return $this->hasMany(BtcMobileMoneyPayout::class);
    }

    public function lightningPayments(): HasMany
    {
        return $this->hasMany(LightningPayment::class);
    }
}
