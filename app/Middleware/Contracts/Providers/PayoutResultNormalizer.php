<?php

namespace App\Middleware\Contracts\Providers;

/** Converts a provider's raw submission/status response into Middleware's normalized event shape. */
interface PayoutResultNormalizer
{
    public function normalizeResult(array $response): array;
}
