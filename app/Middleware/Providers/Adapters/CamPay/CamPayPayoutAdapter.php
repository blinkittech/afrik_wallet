<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\ConfigurablePayoutProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Contracts\Providers\PayoutProviderDiagnostics;

/** Middleware adapter around the existing CamPay API implementation. */
class CamPayPayoutAdapter implements PayoutProvider, PayoutWebhookHandler, PayoutProviderDiagnostics, ConfigurablePayoutProvider, \App\Middleware\Contracts\Providers\PayoutRailCapabilities
{
    public function __construct(private readonly CamPayApiClient $campay)
    {
    }

    public function identifier(): string
    {
        return $this->campay->identifier();
    }

    public function credentialFields(): array
    {
        return [
            'token' => 'API token',
            'username' => 'API username',
            'password' => 'API password',
            'webhook_key' => 'Webhook signing key',
        ];
    }

    public function countries(): array
    {
        return $this->campay->countries();
    }

    public function currencies(): array
    {
        return $this->campay->currencies();
    }

    public function operators(): array
    {
        return $this->campay->operators();
    }

    public function rails(): array
    {
        return ['mobile_money'];
    }

    public function submit(array $transfer): array
    {
        return $this->campay->normalizeResult($this->campay->submit($transfer));
    }

    public function status(string $providerReference): array
    {
        return $this->campay->normalizeResult($this->campay->status($providerReference));
    }

    public function verifyWebhook(array $payload): bool
    {
        return $this->campay->verifyWebhook($payload);
    }

    public function normalizeWebhook(array $payload): array
    {
        return $this->campay->normalizeWebhook($payload);
    }

    public function diagnostics(): array
    {
        return $this->campay->diagnostics();
    }
}
