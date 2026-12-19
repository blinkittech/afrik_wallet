<?php

namespace App\Services\Payouts;

use App\Models\PayoutCurrencyRate;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Database-backed operational market and pricing configuration. */
final class PayoutMarketConfigurationService
{
    public function rate(string $currency, ?string $country = null, ?string $adapter = null): ?array
    {
        if (! Schema::hasTable('payout_currency_rates')) return null;
        $query = PayoutCurrencyRate::query()->with('marketCurrency.market')
            ->where('enabled', true)->where('effective_at', '<=', now())
            ->whereHas('marketCurrency', fn ($q) => $q->where('currency_code', strtoupper($currency))->where('enabled', true)
                ->whereHas('market', fn ($m) => $m->where('enabled', true)));
        if ($country) $query->whereHas('marketCurrency.market', fn ($q) => $q->where('country_code', strtoupper($country)));
        if ($adapter) $query->whereHas('marketCurrency', fn ($q) => $q->where('adapter_identifier', strtolower($adapter)));
        $row = $query->orderByDesc('effective_at')->orderByDesc('id')->first();
        if (!$row) return null;
        return [
            'currency_code' => $row->marketCurrency->currency_code,
            'rate_milli' => $row->rate_milli,
            'rate' => number_format($row->rate_milli / 1000, 3, '.', ''),
            'transaction_charge_bps' => $row->transaction_charge_bps,
            'fixed_charge_minor' => $row->fixed_charge_minor,
            'source' => 'admin_market_configuration',
            'retrieved_at' => now()->toIso8601String(),
            'effective_at' => $row->effective_at?->toIso8601String(),
            'rate_id' => $row->id,
            'country_code' => $row->marketCurrency->market->country_code,
            'adapter_identifier' => $row->marketCurrency->adapter_identifier,
        ];
    }

    public function configured(string $currency): bool
    {
        return $this->rate($currency) !== null;
    }
}
