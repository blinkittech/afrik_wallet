<?php

namespace App\Services\Providers;

/** Optional capability for translating provider-specific responses to Afrik fields. */
interface FiatPayoutResultNormalizer
{
    public function normalizeResult(array $response): array;
}
