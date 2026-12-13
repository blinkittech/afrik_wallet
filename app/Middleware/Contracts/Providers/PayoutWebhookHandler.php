<?php

namespace App\Middleware\Contracts\Providers;

/** Provider-specific webhook authentication and normalization capability. */
interface PayoutWebhookHandler
{
    public function verifyWebhook(array $payload): bool;

    public function normalizeWebhook(array $payload): array;
}
