<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Bitcoin RPC Configuration
    |--------------------------------------------------------------------------
    */

    'enabled' => env('BITCOIN_RPC_ENABLED', false),

    'url' => env('BITCOIN_RPC_URL', 'http://127.0.0.1:8332'),

    'username' => env('BITCOIN_RPC_USER'),

    'password' => env('BITCOIN_RPC_PASSWORD'),

    'wallet' => env('BITCOIN_RPC_WALLET', 'custody_testnet4'),

    'network' => env('BITCOIN_NETWORK', 'testnet4'),

    /*
    | Developer API network profiles. These are deliberately separate from
    | the customer/default Bitcoin connection above. Configure both profiles
    | with the already-running VPS nodes. Never copy credentials between them.
    */
    'networks' => [
        'testnet4' => [
            'enabled' => (bool) env('BITCOIN_TESTNET4_RPC_ENABLED', env('BITCOIN_NETWORK', 'testnet4') === 'testnet4' ? env('BITCOIN_RPC_ENABLED', false) : false),
            'url' => env('BITCOIN_TESTNET4_RPC_URL', env('BITCOIN_NETWORK', 'testnet4') === 'testnet4' ? env('BITCOIN_RPC_URL', 'http://127.0.0.1:48332') : 'http://127.0.0.1:48332'),
            'username' => env('BITCOIN_TESTNET4_RPC_USER', env('BITCOIN_NETWORK', 'testnet4') === 'testnet4' ? env('BITCOIN_RPC_USER') : null),
            'password' => env('BITCOIN_TESTNET4_RPC_PASSWORD', env('BITCOIN_NETWORK', 'testnet4') === 'testnet4' ? env('BITCOIN_RPC_PASSWORD') : null),
            'wallet' => env('BITCOIN_TESTNET4_RPC_WALLET', env('BITCOIN_NETWORK', 'testnet4') === 'testnet4' ? env('BITCOIN_RPC_WALLET', 'custody_testnet4') : 'afrik_developer_testnet4'),
            'expected_chain' => 'testnet4',
            'timeout' => (int) env('BITCOIN_TESTNET4_RPC_TIMEOUT', env('BITCOIN_RPC_TIMEOUT', 20)),
        ],
        'main' => [
            'enabled' => (bool) env('BITCOIN_MAINNET_RPC_ENABLED', env('BITCOIN_NETWORK', 'main') === 'main' ? env('BITCOIN_RPC_ENABLED', false) : false),
            'url' => env('BITCOIN_MAINNET_RPC_URL', env('BITCOIN_NETWORK', 'main') === 'main' ? env('BITCOIN_RPC_URL', 'http://127.0.0.1:8332') : 'http://127.0.0.1:8332'),
            'username' => env('BITCOIN_MAINNET_RPC_USER', env('BITCOIN_NETWORK', 'main') === 'main' ? env('BITCOIN_RPC_USER') : null),
            'password' => env('BITCOIN_MAINNET_RPC_PASSWORD', env('BITCOIN_NETWORK', 'main') === 'main' ? env('BITCOIN_RPC_PASSWORD') : null),
            'wallet' => env('BITCOIN_MAINNET_RPC_WALLET', env('BITCOIN_NETWORK', 'main') === 'main' ? env('BITCOIN_RPC_WALLET', 'custody_mainnet') : 'afrik_developer_mainnet'),
            'expected_chain' => 'main',
            'timeout' => (int) env('BITCOIN_MAINNET_RPC_TIMEOUT', env('BITCOIN_RPC_TIMEOUT', 20)),
        ],
    ],

    'timeout' => env('BITCOIN_RPC_TIMEOUT', 20),

    'deposit_confirmations' => env('BITCOIN_DEPOSIT_CONFIRMATIONS', 1),

    /*
    |--------------------------------------------------------------------------
    | Customer-specific descriptor wallets
    |--------------------------------------------------------------------------
    | Disabled by default until the customer-wallet deposit scanner and
    | withdrawal UTXO ownership rollout has been completed.
    */
    'customer_wallets' => [
        'enabled' => (bool) env('BITCOIN_CUSTOMER_CUSTODY_WALLETS_ENABLED', false),
        'master_key' => env('BITCOIN_CUSTOMER_WALLET_MASTER_KEY'),
        'unlock_timeout' => (int) env('BITCOIN_CUSTOMER_WALLET_UNLOCK_TIMEOUT', 60),
    ],

    'pending_alert_minutes' => env('BITCOIN_PENDING_ALERT_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Bitcoin Payout Configuration
    |--------------------------------------------------------------------------
    */

    'payouts' => [

        'enabled' => env('BITCOIN_PAYOUTS_ENABLED', false),

        'broadcast_enabled' => env(
            'BITCOIN_PAYOUTS_BROADCAST_ENABLED',
            false
        ),

        /*
         * Independent execution safety gate.
         *
         * true  = block new payout execution and recovery.
         * false = allow execution when the other payout switches are enabled.
         *
         * Defaults to true for safety.
         */

        'execution_hold' => env(
            'BITCOIN_PAYOUTS_EXECUTION_HOLD',
            true
        ),

        'max_fee_sats' => (int) env(
            'BITCOIN_PAYOUTS_MAX_FEE_SATS',
            50000
        ),

        'min_confirmations' => (int) env(
            'BITCOIN_PAYOUTS_MIN_CONFIRMATIONS',
            1
        ),

    ],


    /*
    |--------------------------------------------------------------------------
    | Lightning Network Configuration
    |--------------------------------------------------------------------------
    */

    'lightning' => [

        'enabled' => (bool) env('LND_ENABLED', false),

        'network' => env('LND_NETWORK', 'mainnet'),

        'grpc_host' => env('LND_GRPC_HOST', '127.0.0.1'),

        'grpc_port' => (int) env('LND_GRPC_PORT', 10009),

        'rest_host' => env('LND_REST_HOST', '127.0.0.1'),

        'rest_port' => (int) env('LND_REST_PORT', 8080),

        // Keep both endpoints local. Never expose LND REST or gRPC publicly.
        'timeout' => (int) env('LND_REST_TIMEOUT', 15),
        'tls_cert_path' => env('LND_TLS_CERT_PATH', '/var/lib/lnd/tls.cert'),
        'macaroon_path' => env('LND_MACAROON_PATH'),
        'invoice_expiry_seconds' => (int) env('LND_INVOICE_EXPIRY_SECONDS', 1800),
        'max_invoice_sats' => (int) env('LND_MAX_INVOICE_SATS', 100000000),
        'max_payment_fee_sats' => (int) env('LND_MAX_PAYMENT_FEE_SATS', 5000),
        'max_payment_sats' => (int) env('LND_MAX_PAYMENT_SATS', 100000000),
        'payment_timeout_seconds' => (int) env('LND_PAYMENT_TIMEOUT_SECONDS', 60),
        'payment_fee_estimate_timeout_seconds' => (int) env('LND_PAYMENT_FEE_ESTIMATE_TIMEOUT_SECONDS', 15),

    ],


    /*
     * Network-isolated LND profiles. Mainnet retains the legacy LND_* values.
     * Testnet4 remains disabled until its separate LND daemon is installed,
     * synchronized and independently verified.
     */
    'lightning_profiles' => [
        'mainnet' => [
            'enabled' => (bool) env('LND_ENABLED', false),
            'network' => 'mainnet',
            'rest_host' => env('LND_REST_HOST', '127.0.0.1'),
            'rest_port' => (int) env('LND_REST_PORT', 8080),
            'timeout' => (int) env('LND_REST_TIMEOUT', 15),
            'tls_cert_path' => env('LND_TLS_CERT_PATH', '/var/lib/lnd/tls.cert'),
            'macaroon_path' => env('LND_MACAROON_PATH'),
            'max_invoice_sats' => (int) env('LND_MAX_INVOICE_SATS', 100000000),
            'max_payment_sats' => (int) env('LND_MAX_PAYMENT_SATS', 100000000),
            'max_payment_fee_sats' => (int) env('LND_MAX_PAYMENT_FEE_SATS', 5000),
            'payment_timeout_seconds' => (int) env('LND_PAYMENT_TIMEOUT_SECONDS', 60),
            'payment_fee_estimate_timeout_seconds' => (int) env('LND_PAYMENT_FEE_ESTIMATE_TIMEOUT_SECONDS', 15),
            'invoice_expiry_seconds' => (int) env('LND_INVOICE_EXPIRY_SECONDS', 1800),
        ],
        'testnet4' => [
            'enabled' => (bool) env('LND_TESTNET4_ENABLED', false),
            'network' => 'testnet4',
            'rest_host' => env('LND_TESTNET4_REST_HOST', '127.0.0.1'),
            'rest_port' => (int) env('LND_TESTNET4_REST_PORT', 18080),
            'timeout' => (int) env('LND_TESTNET4_REST_TIMEOUT', 15),
            'tls_cert_path' => env('LND_TESTNET4_TLS_CERT_PATH', '/var/lib/lnd-testnet4/tls.cert'),
            'macaroon_path' => env('LND_TESTNET4_MACAROON_PATH', '/var/lib/lnd-testnet4/data/chain/bitcoin/testnet4/admin.macaroon'),
            'max_invoice_sats' => (int) env('LND_TESTNET4_MAX_INVOICE_SATS', 100000000),
            'max_payment_sats' => (int) env('LND_TESTNET4_MAX_PAYMENT_SATS', 100000000),
            'max_payment_fee_sats' => (int) env('LND_TESTNET4_MAX_PAYMENT_FEE_SATS', 5000),
            'payment_timeout_seconds' => (int) env('LND_TESTNET4_PAYMENT_TIMEOUT_SECONDS', 60),
            'payment_fee_estimate_timeout_seconds' => (int) env('LND_TESTNET4_PAYMENT_FEE_ESTIMATE_TIMEOUT_SECONDS', 15),
            'invoice_expiry_seconds' => (int) env('LND_TESTNET4_INVOICE_EXPIRY_SECONDS', 1800),
        ],
    ],
];
