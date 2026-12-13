<?php

namespace App\Middleware\Providers\Adapters\Legacy;

use App\Middleware\Contracts\Providers\PayoutResultNormalizer;
use App\Services\Providers\FiatPayoutResultNormalizer;

/** Compatibility bridge for legacy adapters with webhook and response normalization. */
final class LegacyWebhookNormalizingPayoutProviderBridge extends LegacyWebhookPayoutProviderBridge implements PayoutResultNormalizer
{
    public function normalizeResult(array $response): array
    {
        if (! $this->provider instanceof FiatPayoutResultNormalizer) {
            throw new \LogicException('Legacy payout provider does not support response normalization.');
        }

        return $this->provider->normalizeResult($response);
    }
}
