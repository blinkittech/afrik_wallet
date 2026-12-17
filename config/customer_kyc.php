<?php

return [
    'country' => env('CUSTOMER_KYC_BASE_COUNTRY', 'CM'),
    'transaction_policy' => [
        // These controls apply to BTC Layer 1 sends, Lightning sends and
        // BTC-to-local-fiat payouts. A missing unverified limit policy also
        // fails closed for a country that is not listed here.
        'mandatory_countries' => array_filter(array_map('trim', explode(',', env('CUSTOMER_KYC_MANDATORY_TRANSACTION_COUNTRIES', '')))),
        'restricted_countries' => array_filter(array_map('trim', explode(',', env('CUSTOMER_KYC_RESTRICTED_TRANSACTION_COUNTRIES', '')))),
        'restricted_countries_by_type' => [],
    ],
    'payout_policy' => [
        'kyc_required' => (bool) env('CUSTOMER_KYC_PAYOUT_REQUIRED', true),
        'mandatory_countries' => array_filter(array_map('trim', explode(',', env('CUSTOMER_KYC_MANDATORY_COUNTRIES', '')))),
    ],
    'risk' => [
        // JSON map: {"CM":{"XAF":500000},"NG":{"NGN":1000000}}
        'manual_review_thresholds' => json_decode((string) env('PAYOUT_RISK_MANUAL_REVIEW_THRESHOLDS', '{}'), true) ?: [],
        // Optional hourly velocity rules, keyed by country and denomination.
        // Example: {"CM":{"SAT":{"max_transactions_per_hour":5,"max_amount_per_hour":1000000}}}
        'velocity_limits' => json_decode((string) env('CUSTOMER_KYC_RISK_VELOCITY_LIMITS', '{}'), true) ?: [],
    ],
    'disk' => env('CUSTOMER_KYC_DISK', 'local'),
    'max_file_size_kb' => (int) env('CUSTOMER_KYC_MAX_FILE_SIZE_KB', 10240),
    'identity_document_types' => ['national_id', 'passport'],
    'document_types' => ['national_id', 'passport', 'proof_of_address'],
    'required_document_groups' => [
        ['national_id', 'passport'],
        ['proof_of_address'],
    ],
];
