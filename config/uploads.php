<?php

$pdfKb = (int) env('FP_MAX_PDF_SIZE_KB', 51200);
$imageKb = (int) env('FP_MAX_IMAGE_SIZE_KB', 25600);
$batchFiles = (int) env('FP_MAX_BATCH_FILES', 50);
$totalBatchKb = (int) env('FP_MAX_TOTAL_BATCH_KB', 102400);

return [

    /*
    |--------------------------------------------------------------------------
    | Dedicated Upload Storage Configuration
    |--------------------------------------------------------------------------
    |
    | Disk, directory path, and retention TTL values for isolated uploads.
    |
    */
    'disk' => env('UPLOADS_DISK', 'local'),
    'directory' => env('UPLOADS_DIRECTORY', 'uploads'),
    'session_ttl_minutes' => (int) env('UPLOADS_SESSION_TTL_MINUTES', 120),
    'consuming_ttl_minutes' => (int) env('UPLOADS_CONSUMING_TTL_MINUTES', 360),
    'part_ttl_minutes' => (int) env('UPLOADS_PART_TTL_MINUTES', 30),
    'orphan_grace_minutes' => (int) env('UPLOADS_ORPHAN_GRACE_MINUTES', 60),
    'uploading_stale_seconds' => (int) env('UPLOADS_UPLOADING_STALE_SECONDS', 180),
    'harness_enabled' => (bool) env('UPLOADS_HARNESS', false),

    /*
    |--------------------------------------------------------------------------
    | HEIC / HEIF Dimension Guard Configuration
    |--------------------------------------------------------------------------
    */
    'heic' => [
        'max_megapixels' => (int) env('UPLOADS_HEIC_MAX_MEGAPIXELS', 100),
        'max_header_bytes' => (int) env('UPLOADS_HEIC_MAX_HEADER_BYTES', 2097152),
        'strict_header_parse' => (bool) env('UPLOADS_HEIC_STRICT_HEADER_PARSE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Upload Thumbnail Configuration
    |--------------------------------------------------------------------------
    */
    'previews' => [
        'enabled_profiles' => ['heic_to_pdf'],
        'queue' => env('UPLOADS_PREVIEW_QUEUE', 'thumbnails'),
        // No-progress timeout window in seconds before client stops preview polling
        'poll_timeout_seconds' => (int) env('UPLOADS_PREVIEW_POLL_TIMEOUT_SECONDS', 45),
    ],

    'thumbnails' => [
        'enabled_profiles' => ['heic_to_pdf'],
        'queue' => env('UPLOADS_THUMB_QUEUE', 'thumbnails'),
        // No-progress timeout window in seconds before client stops thumbnail polling
        'poll_timeout_seconds' => (int) env('UPLOADS_THUMB_POLL_TIMEOUT_SECONDS', 45),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tools Using Daily File Quota
    |--------------------------------------------------------------------------
    */
    'daily_quota_tools' => ['heic_to_pdf'],

    /*
    |--------------------------------------------------------------------------
    | Per-Tool Upload Profiles
    |--------------------------------------------------------------------------
    |
    | Size, count, and format rules configured per tool profile.
    |
    */
    'profiles' => [
        'heic_to_pdf' => [
            'allowed_extensions' => ['heic', 'heif'],
            'allowed_mimes' => [
                'image/heic',
                'image/heif',
                'image/heic-sequence',
                'image/heif-sequence',
            ],
            'max_files' => $batchFiles,
            'max_total_bytes' => $totalBatchKb * 1024,
            'max_file_bytes' => $imageKb * 1024,
        ],

        'jpg_to_pdf' => [
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'allowed_mimes' => [
                'image/jpeg',
                'image/png',
                'image/webp',
            ],
            'max_files' => $batchFiles,
            'max_total_bytes' => $totalBatchKb * 1024,
            'max_file_bytes' => $imageKb * 1024,
        ],

        'merge_pdf' => [
            'allowed_extensions' => ['pdf'],
            'allowed_mimes' => [
                'application/pdf',
            ],
            'max_files' => $batchFiles,
            'max_total_bytes' => $totalBatchKb * 1024,
            'max_file_bytes' => $pdfKb * 1024,
        ],

        'compress_pdf' => [
            'allowed_extensions' => ['pdf'],
            'allowed_mimes' => [
                'application/pdf',
            ],
            'max_files' => 1,
            'max_total_bytes' => $pdfKb * 1024,
            'max_file_bytes' => $pdfKb * 1024,
        ],

        'split_pdf' => [
            'allowed_extensions' => ['pdf'],
            'allowed_mimes' => [
                'application/pdf',
            ],
            'max_files' => 1,
            'max_total_bytes' => $pdfKb * 1024,
            'max_file_bytes' => $pdfKb * 1024,
        ],

        'compress_image' => [
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'allowed_mimes' => [
                'image/jpeg',
                'image/png',
                'image/webp',
            ],
            'max_files' => 1,
            'max_total_bytes' => $imageKb * 1024,
            'max_file_bytes' => $imageKb * 1024,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Upload Driver Flags
    |--------------------------------------------------------------------------
    |
    | Per-tool feature flags to enable gradual migration from Livewire native
    | temporary uploads to the dedicated upload module.
    |
    */
    'drivers' => [
        'heic_to_pdf' => env('UPLOADS_DRIVER_HEIC_TO_PDF', 'livewire'),
        'jpg_to_pdf' => env('UPLOADS_DRIVER_JPG_TO_PDF', 'livewire'),
        'merge_pdf' => env('UPLOADS_DRIVER_MERGE_PDF', 'livewire'),
        'compress_pdf' => env('UPLOADS_DRIVER_COMPRESS_PDF', 'livewire'),
        'split_pdf' => env('UPLOADS_DRIVER_SPLIT_PDF', 'livewire'),
        'compress_image' => env('UPLOADS_DRIVER_COMPRESS_IMAGE', 'livewire'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Heartbeat Configuration
    |--------------------------------------------------------------------------
    */
    'heartbeat' => [
        'enabled' => (bool) env('UPLOADS_QUEUE_HEARTBEAT', false),
        'queues' => ['heavy', 'default', 'thumbnails'],
        'stale_seconds' => (int) env('UPLOADS_QUEUE_HEARTBEAT_STALE_SECONDS', 180),
    ],

];
