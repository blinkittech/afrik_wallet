<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\ConfigurablePayoutProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Contracts\Providers\PayoutProviderDiagnostics;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentSchema;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentTester;

/** Middleware adapter around the existing CamPay API implementation. */
class CamPayPayoutAdapter implements PayoutProvider, PayoutWebhookHandler, PayoutProviderDiagnostics, ConfigurablePayoutProvider, PayoutProviderEnvironmentSchema, PayoutProviderEnvironmentTester, \App\Middleware\Contracts\Providers\PayoutRailCapabilities, \App\Middleware\Contracts\Providers\PayoutRecipientSchema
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

    public function environmentSchema(): array
    {
        return [
            'base_url' => ['label' => 'API base URL', 'type' => 'url', 'required_when_active' => true],
            'settings' => [
                'token' => ['label' => 'API token', 'type' => 'secret', 'required_when_active' => false],
                'username' => ['label' => 'API username', 'type' => 'string', 'required_when_active' => false],
                'password' => ['label' => 'API password', 'type' => 'secret', 'required_when_active' => false],
                'webhook_key' => ['label' => 'Webhook signing key', 'type' => 'secret', 'required_when_active' => false],
            ],
            'required_any' => [['token'], ['username', 'password']],
        ];
    }

    public function testEnvironment(string $environment): array
    {
        return $this->campay->testEnvironment($environment);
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

    public function recipientFields(string $country, string $currency, string $rail): array
    {
        if (strtoupper($country) !== 'CM' || strtoupper($currency) !== 'XAF' || strtolower($rail) !== 'mobile_money') {
            return [];
        }
        return ['phone' => ['label' => 'Recipient phone number', 'type' => 'phone', 'required' => true, 'pattern' => '^\+?[0-9]{9,15}$', 'max_length' => 16]];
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
        return $this->campay->verifyPayoutWebhook($payload);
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
