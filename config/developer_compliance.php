<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Private document storage
    |--------------------------------------------------------------------------
    |
    | The current "local" disk points to storage/app/private.
    | This can later be changed to a private S3 or R2 disk.
    |
    */

    'disk' => env('DEVELOPER_COMPLIANCE_DISK', 'local'),

    'max_file_size_kb' => 10240,
];