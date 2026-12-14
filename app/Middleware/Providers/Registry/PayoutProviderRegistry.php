<?php

namespace App\Middleware\Providers\Registry;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Models\PayoutProviderConfiguration;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Middleware-owned, explicitly registered payout adapter catalogue. */
class PayoutProviderRegistry
{
    /** @var array<string, PayoutProvider> */
    private array $providers = [];

    public function register(PayoutProvider $provider, bool $replace = false): void
    {
        $identifier = strtolower(trim($provider->identifier()));
        if ($identifier === '' || ! preg_match('/^[a-z0-9_-]{2,64}$/', $identifier)) {
            throw new InvalidArgumentException('A valid provider identifier is required.');
        }

        if (isset($this->providers[$identifier]) && ! $replace) {
            throw new InvalidArgumentException("Payout provider [{$identifier}] is already registered. Explicit replacement is required.");
        }

        $this->providers[$identifier] = $provider;
    }

    public function get(string $identifier, bool $requireEnabled = true): PayoutProvider
    {
        $key = strtolower(trim($identifier));
        $provider = $this->providers[$key] ?? null;
        if (! $provider) {
            throw new InvalidArgumentException("Payout provider [{$identifier}] is not registered in Middleware.");
        }

        if ($requireEnabled && ! $this->isEnabled($key)) {
            throw new RuntimeException("Payout provider [{$identifier}] is disabled.");
        }

        return $provider;
    }

    public function supporting(string $country, string $currency, string $operator, bool $enabledOnly = true): array
    {
        $country = strtoupper(trim($country));
        $currency = strtoupper(trim($currency));
        $operator = strtoupper(trim($operator));

        return array_values(array_filter($this->providers, function (PayoutProvider $provider) use ($country, $currency, $operator, $enabledOnly): bool {
            if ($enabledOnly && ! $this->isEnabled($provider->identifier())) {
                return false;
            }

            return in_array($country, array_map('strtoupper', $provider->countries()), true)
                && in_array($currency, array_map('strtoupper', $provider->currencies()), true)
                && in_array($operator, array_map('strtoupper', $provider->operators()), true);
        }));
    }

    public function capabilities(bool $enabledOnly = true): array
    {
        $items = [];
        foreach ($this->providers as $identifier => $provider) {
            $enabled = $this->isEnabled($identifier);
            if ($enabledOnly && ! $enabled) {
                continue;
            }
            $items[] = [
                'identifier' => $identifier,
                'enabled' => $enabled,
                'is_default' => self::defaultIdentifier() === $identifier,
                'countries' => array_values($provider->countries()),
                'currencies' => array_values($provider->currencies()),
                'operators' => array_values($provider->operators()),
            ];
        }
        return $items;
    }

    /** @return array<int, array<string, mixed>> */
    public function diagnostics(): array
    {
        $reports = [];
        foreach ($this->providers as $identifier => $provider) {
            $report = $provider instanceof \App\Middleware\Contracts\Providers\PayoutProviderDiagnostics
                ? $provider->diagnostics()
                : ['diagnostics_supported' => false];
            $reports[] = array_merge($report, [
                'identifier' => $identifier,
                'enabled' => $this->isEnabled($identifier),
            ]);
        }
        return $reports;
    }

    /**
     * Effective enablement is deliberately fail-closed:
     *  - the adapter must be present in the code-owned registry;
     *  - its deployment environment switch must be on;
     *  - once the DB catalogue exists, its DB enablement must also be on.
     *
     * This lets operations disable a provider immediately through deployment
     * configuration, while the DB remains the explicit operational approval.
     */
    public function isEnabled(string $identifier): bool
    {
        $key = strtolower(trim($identifier));
        if (! isset($this->providers[$key]) || ! self::deploymentEnabled($key)) {
            return false;
        }

        if (self::configurationTableAvailable()) {
            return (bool) (self::configuration($key)?->enabled ?? false);
        }

        return true;
    }

    public static function defaultIdentifier(): string
    {
        if (self::configurationTableAvailable()) {
            try {
                $configured = self::configurationQuery()->where('is_default', true)->value('identifier');
                return is_string($configured) ? strtolower(trim($configured)) : '';
            } catch (Throwable) {
                return '';
            }
        }

        return strtolower(trim((string) config(
            'middleware.market.default_provider',
            config('services.fiat_payouts.default_provider', '')
        )));
    }

    /** Global and provider deployment kill-switches plus DB approval. */
    public static function defaultEnabled(): bool
    {
        if (! (bool) config('services.fiat_payouts.enabled', false)) {
            return false;
        }

        $identifier = self::defaultIdentifier();
        if ($identifier === '' || ! self::deploymentEnabled($identifier)) {
            return false;
        }

        if (self::configurationTableAvailable()) {
            return (bool) (self::configuration($identifier)?->enabled ?? false);
        }

        return true;
    }

    private static function deploymentEnabled(string $identifier): bool
    {
        // Provider-specific deployment switch is a hard ceiling. It is not
        // overridden by a database row that remains enabled.
        return (bool) config('services.' . $identifier . '.enabled', false);
    }

    private static function configurationTableAvailable(): bool
    {
        try {
            return Schema::hasTable('payout_provider_configurations');
        } catch (Throwable) {
            return false;
        }
    }

    private static function configurationQuery()
    {
        return PayoutProviderConfiguration::query();
    }

    private static function configuration(string $identifier): ?PayoutProviderConfiguration
    {
        try {
            if (! self::configurationTableAvailable()) {
                return null;
            }
            return self::configurationQuery()
                ->where('identifier', strtolower(trim($identifier)))
                ->first();
        } catch (Throwable) {
            return null;
        }
    }
}
