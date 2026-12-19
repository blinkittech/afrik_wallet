<?php

namespace App\Middleware\Pricing;

use RuntimeException;

/**
 * Resolves administrator/deployment supplied USD-to-fiat rates.
 *
 * Rates are stored as milli-units of the currency's major unit per USD.
 * The service intentionally has no public-market fallback. Missing or invalid
 * rates disable quoting for that currency instead of creating unsafe prices.
 */
final class FiatExchangeRateService
{
    public function getRate(string $currencyCode, ?string $countryCode = null, ?string $adapterIdentifier = null): array
    {
        $currency = strtoupper(trim($currencyCode));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new RuntimeException('A valid ISO 4217 currency code is required.');
        }

        // Prefer an enabled, effective admin-managed market rate. The deployment
        // configuration below remains a backwards-compatible bootstrap fallback.
        $marketRate = app(\App\Services\Payouts\PayoutMarketConfigurationService::class)->rate($currency, $countryCode, $adapterIdentifier);
        if ($marketRate !== null) {
            return $marketRate + ['is_stale' => false];
        }

        $configured = config('services.fiat_exchange_rates.'.$currency);
        if ($currency === 'XAF' && ! is_array($configured)) {
            $configured = [
                'rate_milli' => config('services.usd_xaf.rate_milli'),
                'source' => 'admin_configured_usd_xaf',
            ];
        }

        $milli = is_array($configured) ? ($configured['rate_milli'] ?? null) : null;
        if ((! is_int($milli) && ! (is_string($milli) && ctype_digit($milli)))
            || (int) $milli < 1
            || (int) $milli > 1000000000000) {
            throw new RuntimeException("A valid administrator-configured USD/{$currency} rate is unavailable.");
        }

        return [
            'currency_code' => $currency,
            'rate_milli' => (int) $milli,
            'rate' => number_format(((int) $milli) / 1000, 3, '.', ''),
            'source' => is_string($configured['source'] ?? null) && trim($configured['source']) !== ''
                ? trim($configured['source'])
                : 'deployment_configured',
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ];
    }

    public function isConfigured(string $currencyCode, ?string $countryCode = null, ?string $adapterIdentifier = null): bool
    {
        try {
            $this->getRate($currencyCode, $countryCode, $adapterIdentifier);
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }
}
