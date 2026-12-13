<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Middleware market defaults
    |--------------------------------------------------------------------------
    |
    | Cameroon is the initial operating market. Additional markets should be
    | introduced as explicit capability configuration, not provider-specific
    | conditionals spread throughout payment workflows.
    |
    */
    'market' => [
        'base_country' => env('MIDDLEWARE_BASE_COUNTRY', 'CM'),
        'base_currency' => env('MIDDLEWARE_BASE_CURRENCY', 'XAF'),
        'payout_operators' => ['MTN', 'ORANGE'],
        'default_provider' => env('MIDDLEWARE_DEFAULT_PAYOUT_PROVIDER', 'campay'),
    ],
];
