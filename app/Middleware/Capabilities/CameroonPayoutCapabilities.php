<?php

namespace App\Middleware\Capabilities;

/** Initial Cameroon market capability catalogue. */
final class CameroonPayoutCapabilities
{
    public static function catalogue(): array
    {
        return [
            'country' => strtoupper((string) config('middleware.market.base_country', 'CM')),
            'currency' => strtoupper((string) config('middleware.market.base_currency', 'XAF')),
            'payout_operators' => array_values(array_map(
                static fn ($operator) => strtoupper((string) $operator),
                (array) config('middleware.market.payout_operators', ['MTN', 'ORANGE'])
            )),
            'default_provider' => \App\Middleware\Providers\Registry\PayoutProviderRegistry::defaultIdentifier(),
        ];
    }
}
