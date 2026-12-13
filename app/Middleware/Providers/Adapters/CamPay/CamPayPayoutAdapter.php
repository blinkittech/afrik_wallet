<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutResultNormalizer;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Services\Providers\CamPayProvider;
use App\Services\Providers\FiatPayoutProvider;
use App\Services\Providers\FiatPayoutWebhookProvider;
use App\Services\Providers\FiatPayoutResultNormalizer;

/** Middleware adapter around the existing CamPay API implementation. */
class CamPayPayoutAdapter implements PayoutProvider, PayoutWebhookHandler, PayoutResultNormalizer, FiatPayoutProvider, FiatPayoutWebhookProvider, FiatPayoutResultNormalizer
{
    public function __construct(private readonly CamPayProvider $campay)
    {
    }

    public function identifier(): string
    {
        return $this->campay->identifier();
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

    public function submit(array $transfer): array
    {
        return $this->campay->submit($transfer);
    }

    public function status(string $providerReference): array
    {
        return $this->campay->status($providerReference);
    }

    public function verifyWebhook(array $payload): bool
    {
        return $this->campay->verifyWebhook($payload);
    }

    public function normalizeWebhook(array $payload): array
    {
        return $this->campay->normalizeWebhook($payload);
    }

    public function normalizeResult(array $response): array
    {
        return $this->campay->normalizeResult($response);
    }
}
