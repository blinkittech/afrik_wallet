<?php

return [
    'country' => env('CUSTOMER_KYC_BASE_COUNTRY', 'CM'),
    'payout_policy' => [
        // Required is the safe initial default. Administrators can opt into
        // KYC-optional payouts per country after configuring all three limits.
        'kyc_required' => (bool) env('CUSTOMER_KYC_PAYOUT_REQUIRED', true),
        // Deployment owners can hard-lock jurisdictions where local rules require KYC.
        'mandatory_countries' => array_filter(array_map('trim', explode(',', env('CUSTOMER_KYC_MANDATORY_COUNTRIES', '')))),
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
