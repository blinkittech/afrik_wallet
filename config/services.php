<?php

$fiatExchangeRates = json_decode((string) env('FIAT_EXCHANGE_RATES_JSON', '{}'), true);
$fiatExchangeRates = is_array($fiatExchangeRates) ? $fiatExchangeRates : [];

return [
    'n9ne' => [
        'url' => env('N9NE_URL'),
        'notification_dispatch_enabled' => (bool) env(
            'N9NE_NOTIFICATION_DISPATCH_ENABLED',
            trim((string) env('N9NE_URL', '')) !== '' && trim((string) env('N9NE_NOTIFICATION_SECRET', '')) !== '',
        ),
        'notification_secret' => env('N9NE_NOTIFICATION_SECRET'),
        'notification_timeout' => (int) env('N9NE_NOTIFICATION_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'coingecko' => [
        'base_url' => env(
            'COINGECKO_BASE_URL',
            'https://api.coingecko.com/api/v3'
        ),

        'api_key' => env('COINGECKO_API_KEY'),

        'cache_seconds' => env('COINGECKO_CACHE_SECONDS', 60),
    ],

    'fiat_exchange_rates' => $fiatExchangeRates,

    'usd_xaf' => [
        // Admin-managed XAF per USD, stored as milli-XAF. Null disables fiat quotes until configured.
        'rate_milli' => env('USD_XAF_ADMIN_RATE_MILLI'),
    ],

    'turnstile' => [
        'site_key' => env('CLOUDFLARE_TURNSTILE_SITE_KEY'),
        'secret_key' => env('CLOUDFLARE_TURNSTILE_SECRET_KEY'),
        'allowed_hostnames' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CLOUDFLARE_TURNSTILE_HOSTNAMES', ''))
        ))),
        'timeout' => (int) env('CLOUDFLARE_TURNSTILE_TIMEOUT', 8),
    ],

    'fiat_payouts' => [
        'enabled' => (bool) env('FIAT_PAYOUTS_ENABLED', env('BTC_MOBILE_MONEY_ENABLED', false)),
        'default_provider' => env('FIAT_PAYOUT_DEFAULT_PROVIDER', 'campay'),
        'quote_ttl_seconds' => env('FIAT_PAYOUT_QUOTE_TTL_SECONDS'),
        'max_amount_sats' => (int) env('FIAT_PAYOUT_MAX_AMOUNT_SATS', env('BTC_MOBILE_MONEY_MAX_SATS', 100000000)),
        // Optional provider-neutral emergency denylist. Routine activation is
        // managed in AFRIK Admin. Example: FIAT_PAYOUT_DISABLED_PROVIDERS=campay,graph
        'disabled_providers' => array_values(array_filter(array_map(
            static fn ($value) => strtolower(trim($value)),
            explode(',', (string) env('FIAT_PAYOUT_DISABLED_PROVIDERS', ''))
        ))),
    ],

    'campay' => [
        'enabled' => (bool) env('CAMPAY_ENABLED', env('CAMPAY_PAYOUTS_ENABLED', false)),
        'environment' => env('CAMPAY_ENVIRONMENT', 'Production'),
        'base_url' => env('CAMPAY_BASE_URL'),
        'username' => env('CAMPAY_USERNAME'),
        'password' => env('CAMPAY_PASSWORD'),
        'token' => env('CAMPAY_TOKEN'),
        'webhook_key' => env('CAMPAY_WEBHOOK_KEY'),
        'timeout' => (int) env('CAMPAY_TIMEOUT', 15),
    ],

    'graph' => [
        'enabled' => (bool) env('GRAPH_PAYOUTS_ENABLED', true),
        'base_url' => env('GRAPH_BASE_URL', 'https://api.useoval.com'),
        'timeout' => (int) env('GRAPH_TIMEOUT', 25),
    ],

    'btc_mobile_money' => [
        'enabled' => (bool) env('BTC_MOBILE_MONEY_ENABLED', false),
        'quote_ttl_seconds' => (int) env('BTC_MOBILE_MONEY_QUOTE_TTL', 300),
        'external_payment_ttl_seconds' => (int) env('BTC_MOBILE_MONEY_EXTERNAL_PAYMENT_TTL', 1800),
        // On-chain BTC-to-Mobile-Money funding is deliberately stricter than
        // ordinary wallet deposits. CamPay is not called before five confirmations.
        'external_onchain_confirmations' => (int) env('BTC_MOBILE_MONEY_EXTERNAL_CONFIRMATIONS', 5),
        'max_amount_sats' => (int) env('BTC_MOBILE_MONEY_MAX_SATS', 100000000),
        'provider_fee_bps' => (int) env('BTC_MOBILE_MONEY_CAMPAY_FEE_BPS', 100),
        'platform_fee_bps' => (int) env('BTC_MOBILE_MONEY_PLATFORM_FEE_BPS', 0),
        'min_payout_xaf' => (int) env('BTC_MOBILE_MONEY_MIN_PAYOUT_XAF', 500),
    ],

    'bitcoin_collections' => [
        'fee_bps' => (int) env('BITCOIN_COLLECTION_FEE_BPS', 0),
    ],
    'n9ne_internal' => [
        'token' => (string) env('N9NE_AFRIK_INTERNAL_TOKEN', ''),
    ],
];
