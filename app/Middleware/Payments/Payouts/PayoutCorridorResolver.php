<?php

namespace App\Middleware\Payments\Payouts;

use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutTransaction;
use RuntimeException;

/**
 * Resolves an enabled provider from the authorized payout corridor.
 *
 * Selection is based on country, currency, rail and operator. A global
 * default is only a tie-breaker when more than one enabled adapter supports
 * the exact same corridor. It never makes an unsupported adapter eligible.
 */
final class PayoutCorridorResolver
{
    public function __construct(private readonly PayoutProviderRegistry $providers)
    {
    }

    public function resolve(PayoutTransaction $transaction, ?string $preferredIdentifier = null): PayoutProvider
    {
        if (! (bool) config('services.fiat_payouts.enabled', false)) {
            throw new RuntimeException('The global fiat payout deployment switch is disabled.');
        }

        $country = strtoupper(trim((string) $transaction->country_code));
        $currency = strtoupper(trim((string) $transaction->currency_code));
        $rail = strtolower(trim((string) $transaction->payout_rail));
        $operator = strtoupper(trim((string) $transaction->operator));

        if (! preg_match('/^[A-Z]{2}$/', $country)
            || ! preg_match('/^[A-Z]{3}$/', $currency)
            || ! preg_match('/^[a-z0-9_-]{2,40}$/', $rail)
            ) {
            throw new RuntimeException('The payout transaction has incomplete corridor information.');
        }

        $candidates = array_values(array_filter(
            $this->providers->supporting($country, $currency, $operator),
            static fn (PayoutProvider $provider): bool =>
                $provider instanceof PayoutRailCapabilities
                && in_array($rail, array_map(
                    static fn ($value): string => strtolower(trim((string) $value)),
                    $provider->rails()
                ), true)
        ));

        if ($preferredIdentifier !== null && trim($preferredIdentifier) !== '') {
            $preferred = strtolower(trim($preferredIdentifier));
            $candidates = array_values(array_filter($candidates, static fn (PayoutProvider $provider): bool => strtolower($provider->identifier()) === $preferred));
        }

        if ($candidates === []) {
            throw new RuntimeException('No enabled payout provider supports the requested corridor and rail.');
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $default = PayoutProviderRegistry::defaultIdentifier();
        foreach ($candidates as $candidate) {
            if (strtolower(trim($candidate->identifier())) === $default) {
                return $candidate;
            }
        }

        throw new RuntimeException('Multiple payout providers support this corridor, but no eligible default is configured.');
    }
}
