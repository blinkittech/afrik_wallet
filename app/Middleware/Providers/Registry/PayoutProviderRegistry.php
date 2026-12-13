<?php

namespace App\Middleware\Providers\Registry;

use App\Services\Providers\FiatPayoutProviderRegistry as LegacyProviderRegistry;
use App\Middleware\Contracts\Providers\PayoutProvider;

/** Middleware facade over the existing registry, preserving one provider catalogue. */
class PayoutProviderRegistry
{
    public function __construct(private readonly LegacyProviderRegistry $providers)
    {
    }

    public function get(string $identifier, bool $requireEnabled = true): PayoutProvider
    {
        $provider = $this->providers->get($identifier, $requireEnabled);

        if (! $provider instanceof PayoutProvider) {
            throw new \LogicException('Registered payout provider is not exposed through the Middleware provider contract.');
        }

        return $provider;
    }

    public function supporting(string $country, string $currency, string $operator, bool $enabledOnly = true): array
    {
        return array_map(
            fn ($provider) => $provider instanceof PayoutProvider
                ? $provider
                : throw new \LogicException('Registered payout provider is not exposed through the Middleware provider contract.'),
            $this->providers->supporting($country, $currency, $operator, $enabledOnly)
        );
    }

    public function capabilities(bool $enabledOnly = true): array
    {
        return $this->providers->capabilities($enabledOnly);
    }
}
