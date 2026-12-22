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
        'custody_wallet_name',
        'account_xpub',
        'receive_descriptor',
        'change_descriptor',
        'custody_wallet_status',
        'custody_wallet_provisioned_at',
    ];

    protected function casts(): array
    {
        return [
            'account_xpub' => 'encrypted',
            'receive_descriptor' => 'encrypted',
            'change_descriptor' => 'encrypted',
            'custody_wallet_provisioned_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(WalletAddress::class);
    }

    /**
     * General customer receiving addresses only. Dedicated payment-request
     * and external-funding addresses must never be exposed as the wallet's
     * reusable receiving address.
     */
    public function generalDepositAddresses(): HasMany
    {
        return $this->addresses()
            ->where(function ($query): void {
                $query->where('label', 'like', 'afrik-user-%')
                    ->orWhere('label', 'like', 'afrik-customer-custody-%');
            });
    }

    public function activeAddress(): HasMany
    {
        return $this->generalDepositAddresses()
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
