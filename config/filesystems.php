<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', env('NIGHTLIFE_STORAGE', 'local')),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'report_photos' => env('REPORT_PHOTOS_DRIVER', env('NIGHTLIFE_STORAGE', 'local')) === 's3'
            ? [
                'driver' => 's3',
                'key' => env('PRIVATE_S3_KEY', env('AWS_ACCESS_KEY_ID')),
                'secret' => env('PRIVATE_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
                'region' => env('PRIVATE_S3_REGION', env('AWS_DEFAULT_REGION', 'auto')),
                'bucket' => env('PRIVATE_S3_BUCKET', env('AWS_BUCKET')),
                'endpoint' => env('PRIVATE_S3_ENDPOINT', env('AWS_ENDPOINT')),
                'use_path_style_endpoint' => env('PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
                'root' => env('REPORT_PHOTOS_S3_PREFIX', 'incident_photos'),
                'visibility' => 'private',
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/private/incident_photos'),
                'visibility' => 'private',
                'throw' => false,
                'report' => false,
            ],

        'private_s3' => [
            'driver' => 's3',
            'key' => env('PRIVATE_S3_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('PRIVATE_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('PRIVATE_S3_REGION', env('AWS_DEFAULT_REGION', 'auto')),
            'bucket' => env('PRIVATE_S3_BUCKET', env('AWS_BUCKET')),
            'endpoint' => env('PRIVATE_S3_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],

        'private_uploads' => env('PRIVATE_STORAGE_DRIVER', env('NIGHTLIFE_STORAGE', 'local')) === 's3'
            ? [
                'driver' => 's3',
                'key' => env('PRIVATE_S3_KEY', env('AWS_ACCESS_KEY_ID')),
                'secret' => env('PRIVATE_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
                'region' => env('PRIVATE_S3_REGION', env('AWS_DEFAULT_REGION', 'auto')),
                'bucket' => env('PRIVATE_S3_BUCKET', env('AWS_BUCKET')),
                'endpoint' => env('PRIVATE_S3_ENDPOINT', env('AWS_ENDPOINT')),
                'use_path_style_endpoint' => env('PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
                'visibility' => 'private',
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/private'),
                'serve' => true,
                'throw' => false,
                'report' => false,
            ],

        'vendor_qr' => env('VENDOR_QR_DRIVER', env('NIGHTLIFE_STORAGE', 'local')) === 's3'
            ? [
                'driver' => 's3',
                'key' => env('PRIVATE_S3_KEY', env('AWS_ACCESS_KEY_ID')),
                'secret' => env('PRIVATE_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
                'region' => env('PRIVATE_S3_REGION', env('AWS_DEFAULT_REGION', 'auto')),
                'bucket' => env('PRIVATE_S3_BUCKET', env('AWS_BUCKET')),
                'endpoint' => env('PRIVATE_S3_ENDPOINT', env('AWS_ENDPOINT')),
                'use_path_style_endpoint' => env('PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
                'visibility' => 'private',
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/public'),
                'visibility' => 'public',
                'throw' => false,
                'report' => false,
            ],

        'public' => env('PUBLIC_STORAGE_DRIVER', env('NIGHTLIFE_STORAGE', 'local')) === 's3'
            ? [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION'),
                'bucket' => env('AWS_BUCKET'),
                'url' => env('AWS_PUBLIC_URL', env('AWS_URL')),
                'endpoint' => env('AWS_ENDPOINT'),
                'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/public'),
                'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
                'visibility' => 'public',
                'throw' => false,
                'report' => false,
            ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_PUBLIC_URL', env('AWS_URL')),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
