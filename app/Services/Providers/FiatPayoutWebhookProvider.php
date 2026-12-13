<?php

namespace App\Services\Providers;

/** Optional capability implemented by providers that authenticate callbacks. */
interface FiatPayoutWebhookProvider
{
    public function verifyWebhook(array $payload): bool;

    /** Translate a verified provider callback into Afrik's stable event shape. */
    public function normalizeWebhook(array $payload): array;
}
