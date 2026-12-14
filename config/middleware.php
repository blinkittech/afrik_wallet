<?php

use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;

$currencyMap = json_decode((string) env('MIDDLEWARE_CURRENCY_BY_COUNTRY', '{"CM":"XAF"}'), true);

return [
    'market' => [
        'base_country' => env('MIDDLEWARE_BASE_COUNTRY', 'CM'),
        'base_currency' => env('MIDDLEWARE_BASE_CURRENCY', 'XAF'),
        'currency_by_country' => is_array($currencyMap) ? $currencyMap : ['CM' => 'XAF'],
        'payout_operators' => ['MTN', 'ORANGE'],
        'default_provider' => env('MIDDLEWARE_DEFAULT_PAYOUT_PROVIDER', 'campay'),
        // Legacy null-provider payout rows predate provider identity persistence.
        'legacy_provider_identifier' => env('MIDDLEWARE_LEGACY_PAYOUT_PROVIDER', 'campay'),
    ],

    /*
     * This is a code-owned adapter allowlist. Environment variables may
     * configure credentials and deployment gates, but cannot load arbitrary
     * PHP classes or install an adapter dynamically.
     */
    'payout_providers' => [
        'campay' => [
            'adapter' => CamPayPayoutAdapter::class,
        ],
    ],
];
