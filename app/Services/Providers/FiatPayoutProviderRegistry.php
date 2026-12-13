<?php

namespace App\Services\Providers;

use InvalidArgumentException;
use RuntimeException;

/** Resolves enabled provider adapters without binding the application to one vendor. */
class FiatPayoutProviderRegistry
{
    /** @var array<string, FiatPayoutProvider> */
    private array $providers = [];

    public function register(FiatPayoutProvider $provider): void
    {
        $this->providers[strtolower($provider->identifier())] = $provider;
    }

    public function get(string $identifier, bool $requireEnabled = true): FiatPayoutProvider
    {
        $key = strtolower(trim($identifier));
        $provider = $this->providers[$key] ?? null;

        if (! $provider) {
            throw new InvalidArgumentException("Fiat payout provider [{$identifier}] is not registered.");
        }

        if ($requireEnabled && ! (bool) config("services.{$key}.enabled", false)) {
            throw new RuntimeException("Fiat payout provider [{$identifier}] is disabled.");
        }

        return $provider;
    }

    /** Whether the configured default adapter is enabled for new operations. */
    public static function defaultEnabled(): bool
    {
        $identifier = strtolower(trim((string) config('services.fiat_payouts.default_provider', 'campay')));

        return (bool) config('services.fiat_payouts.enabled', false)
            && (bool) config("services.{$identifier}.enabled", false);
    }

    public function default(): FiatPayoutProvider
    {
        $identifier = (string) config('services.fiat_payouts.default_provider', 'campay');
        return $this->get($identifier, false);
    }


    /** Resolve providers capable of the requested country/currency/operator tuple. */
    public function supporting(string $country, string $currency, string $operator, bool $enabledOnly = true): array
    {
        $country = strtoupper(trim($country));
        $currency = strtoupper(trim($currency));
        $operator = strtoupper(trim($operator));

        return array_values(array_filter($this->providers, function (FiatPayoutProvider $provider) use ($country, $currency, $operator, $enabledOnly): bool {
            $identifier = strtolower($provider->identifier());
            if ($enabledOnly && ! (bool) config("services.{$identifier}.enabled", false)) {
                return false;
            }

            return in_array($country, array_map('strtoupper', $provider->countries()), true)
                && in_array($currency, array_map('strtoupper', $provider->currencies()), true)
                && in_array($operator, array_map('strtoupper', $provider->operators()), true);
        }));
    }

    /** Public, credential-free capability catalogue for middleware discovery. */
    public function capabilities(bool $enabledOnly = true): array
    {
        return array_values(array_filter(array_map(function (FiatPayoutProvider $provider) use ($enabledOnly): ?array {
            $identifier = strtolower($provider->identifier());
            $enabled = (bool) config("services.{$identifier}.enabled", false);
            if ($enabledOnly && ! $enabled) {
                return null;
            }

            return [
                'identifier' => $identifier,
                'enabled' => $enabled,
                'countries' => array_values($provider->countries()),
                'currencies' => array_values($provider->currencies()),
                'operators' => array_values($provider->operators()),
            ];
        }, $this->providers)));
    }

    public function available(): array
    {
        return array_values(array_filter(array_map(
            fn (FiatPayoutProvider $provider) => (bool) config('services.'.strtolower($provider->identifier()).'.enabled', false)
                ? [
                    'identifier' => $provider->identifier(),
                    'countries' => $provider->countries(),
                    'currencies' => $provider->currencies(),
                    'operators' => $provider->operators(),
                ] : null,
            $this->providers
        )));
    }
}
