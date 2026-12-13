<?php

namespace App\Middleware\Providers\Registry;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Providers\Adapters\Legacy\LegacyPayoutProviderBridge;
use App\Middleware\Providers\Adapters\Legacy\LegacyWebhookPayoutProviderBridge;
use App\Middleware\Providers\Adapters\Legacy\LegacyNormalizingPayoutProviderBridge;
use App\Middleware\Providers\Adapters\Legacy\LegacyWebhookNormalizingPayoutProviderBridge;
use App\Services\Providers\FiatPayoutResultNormalizer;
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

        return $this->bridges[$key] ??= $this->bridge($provider);
    }

    public function supporting(string $country, string $currency, string $operator, bool $enabledOnly = true): array
    {
        return array_map(
            fn ($provider) => $provider instanceof PayoutProvider ? $provider : $this->bridge($provider),
            $this->providers->supporting($country, $currency, $operator, $enabledOnly)
        );
    }

    /** Whether the Middleware-selected default adapter is enabled for new operations. */
    public static function defaultEnabled(): bool
    {
        $identifier = strtolower(trim((string) config(
            'middleware.market.default_provider',
            config('services.fiat_payouts.default_provider', 'campay')
        )));

        return $identifier !== ''
            && (bool) config('services.fiat_payouts.enabled', false)
            && (bool) config("services.{$identifier}.enabled", false);
    }

    private function bridge($provider): PayoutProvider
    {
        $webhook = $provider instanceof FiatPayoutWebhookProvider;
        $normalizer = $provider instanceof FiatPayoutResultNormalizer;

        if ($webhook && $normalizer) {
            return new LegacyWebhookNormalizingPayoutProviderBridge($provider);
        }
        if ($webhook) {
            return new LegacyWebhookPayoutProviderBridge($provider);
        }
        if ($normalizer) {
            return new LegacyNormalizingPayoutProviderBridge($provider);
        }

        return new LegacyPayoutProviderBridge($provider);
    }

    public function capabilities(bool $enabledOnly = true): array
    {
        return $this->providers->capabilities($enabledOnly);
    }
}
