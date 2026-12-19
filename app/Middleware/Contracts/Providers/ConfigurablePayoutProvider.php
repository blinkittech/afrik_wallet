<?php

namespace App\Middleware\Contracts\Providers;

/**
 * Optional contract for reviewed adapters whose credentials can be managed
 * through the AFRIK administrator API. Secret values are never read back.
 */
interface ConfigurablePayoutProvider
{
    /**
     * Return supported credential keys mapped to safe administrator labels.
     *
     * @return array<string, string>
     */
    public function credentialFields(): array;
}
