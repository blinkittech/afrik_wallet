<?php

use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;

$currencyMap = json_decode((string) env('MIDDLEWARE_CURRENCY_BY_COUNTRY', '{"CM":"XAF"}'), true);

return [
    'market' => [
        'base_country' => env('MIDDLEWARE_BASE_COUNTRY', 'CM'),
        'base_currency' => env('MIDDLEWARE_BASE_CURRENCY', 'XAF'),
        // Deprecated compatibility map for legacy compliance and transaction-limit APIs.
        // Runtime payout corridor discovery uses payout_markets database records only.
        'currency_by_country' => is_array($currencyMap) ? $currencyMap : ['CM' => 'XAF'],
        'payout_operators' => ['MTN', 'ORANGE'],
        'default_provider' => env('MIDDLEWARE_DEFAULT_PAYOUT_PROVIDER', 'campay'),
        // Legacy null-provider payout rows predate provider identity persistence.
        'legacy_provider_identifier' => env('MIDDLEWARE_LEGACY_PAYOUT_PROVIDER', 'campay'),
    ],

    /*
     * This is a code-owned adapter allowlist. Adapter classes are reviewed
     * and registered by deployment code. Provider credentials may be stored
     * in the encrypted provider catalogue when the adapter implements the
     * configurable-provider contract. Environment variables remain available
     * as deployment fallbacks and hard execution gates.
     */
    'payout_providers' => [
        'campay' => [
            'adapter' => CamPayPayoutAdapter::class,
        ],
        'graph' => [
            'adapter' => GraphNipPayoutAdapter::class,
        ],
    ],
];
