<?php

return [
    'upload_max_kb' => (int) env('RMC_UPLOAD_MAX_KB', 10240),
    'max_rows' => (int) env('RMC_MAX_IMPORT_ROWS', 10000),
    'max_columns' => 200,
    'max_uncompressed_bytes' => 100 * 1024 * 1024,
    'a3_overuse_default_percent' => 0,
    'admin_name' => env('RMC_ADMIN_NAME', 'Administrator'),
    'admin_email' => env('RMC_ADMIN_EMAIL', 'admin@rmc.local'),
    'admin_password' => env('RMC_ADMIN_PASSWORD'),
];
