<?php

use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;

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
     * This is a code-owned adapter allowlist. Adapter classes are reviewed
     * and registered by deployment code. Provider credentials may be stored
     * in the encrypted provider catalogue when the adapter implements the
     * configurable-provider contract. Environment variables remain available
     * as deployment fallbacks and hard execution gates.
     */
    /*
     * Code-owned market definitions. These describe recipient input and
     * pricing metadata, not provider approval. A corridor is advertised only
     * when a registered, enabled adapter supports the exact country, currency,
     * operator and rail and an approved FX rate is configured.
     *
     * To add a market, define its ISO codes, currency minor-unit exponent,
     * recipient fields, rails, operators, fees and limits here, then register
     * an adapter whose declared capabilities intersect with this definition.
     */
    'markets' => [
        'CM' => [
            'name' => 'Cameroon',
            'enabled' => true,
            'currencies' => [
                'XAF' => [
                    'name' => 'Central African CFA franc',
                    'minor_unit_exponent' => 0,
                    'enabled' => true,
                    'payout_rails' => [
                        'mobile_money' => [
                            'enabled' => true,
                            'operators' => ['MTN', 'ORANGE'],
                            'recipient_reference_field' => 'phone',
                            'recipient_fields' => [
                                'phone' => [
                                    'label' => 'Mobile Money number',
                                    'normalizer' => 'phone',
                                    'required' => true,
                                    'pattern' => '^2376[0-9]{8}$',
                                    'max_length' => 20,
                                ],
                            ],
                            'provider_fee_bps' => (int) env('CM_XAF_PROVIDER_FEE_BPS', env('BTC_MOBILE_MONEY_CAMPAY_FEE_BPS', 100)),
                            'platform_fee_bps' => (int) env('CM_XAF_PLATFORM_FEE_BPS', env('BTC_MOBILE_MONEY_PLATFORM_FEE_BPS', 0)),
                            'minimum_payout_minor' => (int) env('CM_XAF_MIN_PAYOUT_MINOR', env('BTC_MOBILE_MONEY_MIN_PAYOUT_XAF', 500)),
                            'maximum_amount_sats' => (int) env('CM_XAF_MAX_AMOUNT_SATS', env('BTC_MOBILE_MONEY_MAX_SATS', 100000000)),
                            'rate_markup_minor_per_btc' => (int) env('CM_XAF_RATE_MARKUP_MINOR_PER_BTC', 20),
                        ],
                    ],
                ],
            ],
        ],
    ],

    'payout_providers' => [
        'campay' => [
            'adapter' => CamPayPayoutAdapter::class,
        ],
        'graph' => [
            'adapter' => GraphNipPayoutAdapter::class,
        ],
    ],
];
