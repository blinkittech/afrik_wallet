<?php

namespace App\Middleware\Providers\Registry;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Providers\Adapters\Legacy\LegacyPayoutProviderBridge;
use App\Middleware\Providers\Adapters\Legacy\LegacyWebhookPayoutProviderBridge;
use App\Services\Providers\FiatPayoutWebhookProvider;
use App\Services\Providers\FiatPayoutProviderRegistry as LegacyProviderRegistry;

/** Middleware facade over the existing provider catalogue. */
class PayoutProviderRegistry
{
    /** @var array<string, PayoutProvider> */
    private array $bridges = [];

    public function __construct(private readonly LegacyProviderRegistry $providers)
    {
    }

    public function get(string $identifier, bool $requireEnabled = true): PayoutProvider
    {
        $provider = $this->providers->get($identifier, $requireEnabled);

        if ($provider instanceof PayoutProvider) {
            return $provider;
        }

        $key = strtolower(trim($identifier));

        return $this->bridges[$key] ??= $provider instanceof FiatPayoutWebhookProvider
            ? new LegacyWebhookPayoutProviderBridge($provider)
            : new LegacyPayoutProviderBridge($provider);
    }

    public function supporting(string $country, string $currency, string $operator, bool $enabledOnly = true): array
    {
        return array_map(
            fn ($provider) => $provider instanceof PayoutProvider
                ? $provider
                : ($provider instanceof FiatPayoutWebhookProvider
                    ? new LegacyWebhookPayoutProviderBridge($provider)
                    : new LegacyPayoutProviderBridge($provider)),
            $this->providers->supporting($country, $currency, $operator, $enabledOnly)
        );
    }

    public function capabilities(bool $enabledOnly = true): array
    {
        return $this->providers->capabilities($enabledOnly);
    }
}
