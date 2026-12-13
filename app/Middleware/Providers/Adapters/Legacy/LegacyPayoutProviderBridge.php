<?php

namespace App\Middleware\Providers\Adapters\Legacy;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Services\Providers\FiatPayoutProvider;

/**
 * Transitional bridge for providers registered through the legacy catalogue.
 * Provider-specific webhook capabilities remain behind the Middleware boundary.
 */
class LegacyPayoutProviderBridge implements PayoutProvider
{
    public function __construct(protected readonly FiatPayoutProvider $provider)
    {
    }

    public function identifier(): string
    {
        return $this->provider->identifier();
    }

    public function countries(): array
    {
        return $this->provider->countries();
    }

    public function currencies(): array
    {
        return $this->provider->currencies();
    }

    public function operators(): array
    {
        return $this->provider->operators();
    }

    public function submit(array $transfer): array
    {
        return $this->provider->submit($transfer);
    }

    public function status(string $providerReference): array
    {
        return $this->provider->status($providerReference);
    }

}
