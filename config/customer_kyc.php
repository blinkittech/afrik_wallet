<?php

return [
    'country' => env('CUSTOMER_KYC_BASE_COUNTRY', 'CM'),
    'disk' => env('CUSTOMER_KYC_DISK', 'local'),
    'max_file_size_kb' => (int) env('CUSTOMER_KYC_MAX_FILE_SIZE_KB', 10240),
    'identity_document_types' => ['national_id', 'passport'],
    'document_types' => ['national_id', 'passport', 'proof_of_address'],
    'required_document_groups' => [
        ['national_id', 'passport'],
        ['proof_of_address'],
    ],
];
