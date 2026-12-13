<?php

namespace App\Middleware\Providers\Adapters\Legacy;

use App\Services\Providers\FiatPayoutWebhookProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;

/** Transitional bridge for legacy adapters that also authenticate webhooks. */
class LegacyWebhookPayoutProviderBridge extends LegacyPayoutProviderBridge implements PayoutWebhookHandler
{
    private function webhookProvider(): FiatPayoutWebhookProvider
    {
        $instance = $this->provider;

        if (! $instance instanceof FiatPayoutWebhookProvider) {
            throw new \LogicException('Legacy payout provider does not support webhook verification.');
        }

        return $instance;
    }

    public function verifyWebhook(array $payload): bool
    {
        return $this->webhookProvider()->verifyWebhook($payload);
    }

    public function normalizeWebhook(array $payload): array
    {
        return $this->webhookProvider()->normalizeWebhook($payload);
    }
}
