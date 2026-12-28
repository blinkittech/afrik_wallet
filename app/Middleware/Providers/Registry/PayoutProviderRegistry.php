<?php

namespace App\Middleware\Providers\Registry;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentSchema;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentTester;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutProviderEnvironment;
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

            return in_array($country, $this->effectiveCapabilities($provider, 'countries'), true)
                && in_array($currency, $this->effectiveCapabilities($provider, 'currencies'), true)
                && ($operator === '' || in_array($operator, $this->effectiveCapabilities($provider, 'operators'), true));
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
                'countries' => $this->effectiveCapabilities($provider, 'countries'),
                'currencies' => $this->effectiveCapabilities($provider, 'currencies'),
                'operators' => $this->effectiveCapabilities($provider, 'operators'),
                'supported_countries' => $this->normalizeCapabilities($provider->countries()),
                'supported_currencies' => $this->normalizeCapabilities($provider->currencies()),
                'supported_operators' => $this->normalizeCapabilities($provider->operators()),
                'rails' => $provider instanceof \App\Middleware\Contracts\Providers\PayoutRailCapabilities
                    ? array_values($provider->rails()) : [],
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
     *  - its optional emergency deployment kill switch must be on;
     *  - once the DB catalogue exists, its DB enablement must also be on.
     *
     * Routine provider activation is database-managed. Deployment switches
     * are reserved for emergency shutdown, not normal adapter configuration.
     */
    public function isEnabled(string $identifier): bool
    {
        $key = strtolower(trim($identifier));
        if (! isset($this->providers[$key]) || ! self::deploymentEnabled($key)) {
            return false;
        }

        if (self::configurationTableAvailable() && ! (bool) (self::configuration($key)?->enabled ?? false)) {
            return false;
        }

        $provider = $this->providers[$key];
        if ($provider instanceof PayoutProviderEnvironmentSchema) {
            try {
                if (Schema::hasTable('payout_provider_environments')) {
                    $hasManagedEnvironments = PayoutProviderEnvironment::query()
                        ->where('provider_identifier', $key)
                        ->exists();
                    if ($hasManagedEnvironments) {
                        if (! $provider instanceof PayoutProviderEnvironmentTester) {
                            return false;
                        }
                        $activeEnvironment = PayoutProviderEnvironment::query()
                            ->where('provider_identifier', $key)
                            ->where('enabled', true)
                            ->where('active', true)
                            ->first();
                        if (! $activeEnvironment || ! $activeEnvironment->last_test_passed
                            || ! is_string($activeEnvironment->tested_settings_hash)) {
                            return false;
                        }
                        $currentSettingsHash = $key === 'campay'
                            ? \App\Middleware\Providers\Adapters\CamPay\CamPayEnvironmentConfiguration::fingerprint($activeEnvironment)
                            : hash('sha256', json_encode([
                                'base_url' => $activeEnvironment->base_url,
                                'settings' => is_array($activeEnvironment->settings) ? $activeEnvironment->settings : [],
                            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                        if (! hash_equals($activeEnvironment->tested_settings_hash, $currentSettingsHash)) {
                            return false;
                        }
                    }
                }
            } catch (Throwable) {
                return false;
            }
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

    /** Global deployment switch, emergency provider denylist and DB approval. */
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
        // Only an explicit emergency kill switch in deployment config can
        // override database activation. Routine provider activation and
        // credentials are managed through the administrator API.
        $disabled = array_values(array_unique(array_map('strtolower', (array) config('services.fiat_payouts.disabled_providers', []))));
        return ! in_array($identifier, $disabled, true);
    }


    /**
     * Database routing configuration can only narrow code-registered adapter
     * capabilities. It can never grant a country, currency or operator that
     * the reviewed adapter does not implement.
     */
    private function effectiveCapabilities(PayoutProvider $provider, string $field): array
    {
        $method = $field;
        $supported = $this->normalizeCapabilities($provider->{$method}());
        if (! self::configurationTableAvailable()) {
            return $supported;
        }

        $configuration = self::configuration($provider->identifier());
        if (! $configuration) {
            // New code-registered adapters remain visible to catalogue sync,
            // but cannot route while their database approval row is absent.
            return $supported;
        }

        $configured = $configuration->{$field};
        if (! is_array($configured)) {
            return [];
        }

        $configured = $this->normalizeCapabilities($configured);
        return array_values(array_intersect($supported, $configured));
    }

    private function normalizeCapabilities(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($value): string => strtoupper(trim((string) $value)),
            $values,
        ), static fn (string $value): bool => $value !== '')));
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
