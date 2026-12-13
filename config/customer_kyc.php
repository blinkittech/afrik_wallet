<?php

return [
    'country' => env('CUSTOMER_KYC_BASE_COUNTRY', 'CM'),
    'payout_policy' => [
        'kyc_required' => (bool) env('CUSTOMER_KYC_PAYOUT_REQUIRED', true),
        'mandatory_countries' => array_filter(array_map('trim', explode(',', env('CUSTOMER_KYC_MANDATORY_COUNTRIES', '')))),
    ],
    'risk' => [
        // JSON map: {"CM":{"XAF":500000},"NG":{"NGN":1000000}}
        'manual_review_thresholds' => json_decode((string) env('PAYOUT_RISK_MANUAL_REVIEW_THRESHOLDS', '{}'), true) ?: [],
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
