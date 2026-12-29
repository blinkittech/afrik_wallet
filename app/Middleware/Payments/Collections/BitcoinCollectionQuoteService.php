<?php

namespace App\Middleware\Payments\Collections;

use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\FiatExchangeRateService;
use InvalidArgumentException;
use RuntimeException;

final class BitcoinCollectionQuoteService
{
    private const CURRENCY_EXPONENTS = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3,
        'OMR' => 3, 'TND' => 3,
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0,
        'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0,
        'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0,
        'XOF' => 0, 'XPF' => 0,
    ];

    public function __construct(
        private readonly BitcoinUsdMarketPriceService $bitcoinPrice,
        private readonly FiatExchangeRateService $fiatRates,
    ) {}

    /** @return array{currency:string,currency_exponent:int,amount_minor:int} */
    public function normalizeAmount(string $amount, string $currency): array
    {
        $currency = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('A valid ISO 4217 currency is required.');
        }
        $exponent = self::CURRENCY_EXPONENTS[$currency] ?? 2;
        $amountMinor = $this->toMinorUnits($amount, $exponent);
        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Collection amount must be greater than zero.');
        }
        return ['currency' => $currency, 'currency_exponent' => $exponent, 'amount_minor' => $amountMinor];
    }

    public function assertCurrencyRateAvailable(string $currency): void
    {
        $currency = strtoupper(trim($currency));
        if ($currency !== 'USD') {
            $this->resolveFiatRate($currency);
        }
    }

    /** @return array<string, int|string> */
    public function quote(string $amount, string $currency): array
    {
        $normalized = $this->normalizeAmount($amount, $currency);
        $currency = $normalized['currency'];
        $exponent = $normalized['currency_exponent'];
        $amountMinor = $normalized['amount_minor'];

        $feeBps = (int) config('services.bitcoin_collections.fee_bps', 0);
        if ($feeBps < 0 || $feeBps > 5000) {
            throw new RuntimeException('Bitcoin collection fee configuration is invalid.');
        }

        if ($amountMinor > intdiv(PHP_INT_MAX, max(1, 10000 + $feeBps))) {
            throw new InvalidArgumentException('Collection amount exceeds the supported range.');
        }

        $feeMinor = $feeBps === 0
            ? 0
            : intdiv(($amountMinor * $feeBps) + 9999, 10000);
        $totalMinor = $amountMinor + $feeMinor;

        $fiatRate = $this->resolveFiatRate($currency);
        $btcMarket = $this->bitcoinPrice->getBtcUsd();
        if (! $btcMarket || ! is_numeric($btcMarket['rate'] ?? null) || (float) $btcMarket['rate'] <= 0
            || (bool) ($btcMarket['is_stale'] ?? false)) {
            throw new RuntimeException('A current Bitcoin/USD market price is unavailable.');
        }

        $fiatPerUsdMilli = (int) ($fiatRate['rate_milli'] ?? 0);
        $btcUsd = (float) $btcMarket['rate'];
        if ($fiatPerUsdMilli < 1 || $btcUsd <= 0) {
            throw new RuntimeException('A valid fiat or Bitcoin exchange rate is unavailable.');
        }

        $requestedSats = $this->fiatMinorToSats($amountMinor, $exponent, $fiatPerUsdMilli, $btcUsd);
        $totalSats = $this->fiatMinorToSats($totalMinor, $exponent, $fiatPerUsdMilli, $btcUsd);
        $feeSats = $feeMinor > 0 ? max(1, $totalSats - $requestedSats) : 0;
        $totalSats = $requestedSats + $feeSats;
        if ($totalSats < 1 || $requestedSats < 1) {
            throw new InvalidArgumentException('The amount is too small to quote in satoshis.');
        }

        return [
            'currency' => $currency,
            'currency_exponent' => $exponent,
            'requested_amount_minor' => $amountMinor,
            'fee_amount_minor' => $feeMinor,
            'total_amount_minor' => $totalMinor,
            'fee_rate_bps' => $feeBps,
            'fiat_rate_milli' => $fiatPerUsdMilli,
            'btc_usd_rate' => number_format($btcUsd, 8, '.', ''),
            'requested_amount_sats' => $requestedSats,
            'fee_amount_sats' => $feeSats,
            'total_amount_sats' => $totalSats,
            'fiat_rate_source' => (string) ($fiatRate['source'] ?? 'configured'),
            'fiat_rate_retrieved_at' => (string) ($fiatRate['retrieved_at'] ?? now()->toIso8601String()),
            'btc_price_retrieved_at' => (string) ($btcMarket['retrieved_at'] ?? now()->toIso8601String()),
        ];
    }

    private function resolveFiatRate(string $currency): array
    {
        if ($currency === 'USD') {
            return ['currency_code' => 'USD', 'rate_milli' => 1000, 'source' => 'identity'];
        }

        try {
            $rate = $this->fiatRates->getRate($currency);
            if ((int) ($rate['rate_milli'] ?? 0) < 1) {
                throw new RuntimeException('The configured fiat exchange rate is invalid.');
            }
            return $rate;
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException("An administrator-configured exchange rate is unavailable for {$currency}.", previous: $exception);
        }
    }

    private function toMinorUnits(string $amount, int $exponent): int
    {
        $amount = trim($amount);
        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/', $amount, $matches)) {
            throw new InvalidArgumentException('Enter a positive amount using decimal notation.');
        }

        $fraction = $matches[2] ?? '';
        if (strlen($fraction) > $exponent) {
            throw new InvalidArgumentException("This currency supports at most {$exponent} decimal places.");
        }

        $factor = 10 ** $exponent;
        $whole = (int) $matches[1];
        $fractional = $exponent > 0 ? (int) str_pad($fraction, $exponent, '0') : 0;
        if ($whole > intdiv(PHP_INT_MAX - $fractional, $factor)) {
            throw new InvalidArgumentException('Collection amount exceeds the supported range.');
        }

        return ($whole * $factor) + $fractional;
    }

    private function fiatMinorToSats(int $minor, int $exponent, int $fiatPerUsdMilli, float $btcUsd): int
    {
        $fiatMajor = $minor / (10 ** $exponent);
        $usd = $fiatMajor * (1000 / $fiatPerUsdMilli);
        $sats = (int) ceil(($usd / $btcUsd) * 100_000_000);
        if ($sats < 0 || $sats > 2_100_000_000_000_000) {
            throw new InvalidArgumentException('Quoted Bitcoin amount is outside the supported range.');
        }
        return $sats;
    }
}
