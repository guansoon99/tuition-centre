<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | User-Uploads Disk
    |--------------------------------------------------------------------------
    |
    | Disk name used by \App\Support\StoredFile — the abstraction all user
    | uploads (banners, announcement images, course banners, site logo,
    | Quill inline images) flow through. Defaults to 'public' (local
    | filesystem, served via /storage symlink). Set UPLOADS_DISK=r2 in .env
    | to flip everything to Cloudflare R2 without changing any code.
    |
    */

    'uploads_disk' => env('UPLOADS_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been set up for each driver as an example of the required values.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            // Relative URL so it works regardless of dev port or prod domain.
            // Override via PUBLIC_DISK_URL if you ever serve assets from a CDN.
            'url' => env('PUBLIC_DISK_URL', '/storage'),
            'visibility' => 'public',
            'throw' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
        ],

        /*
         * PRIVATE bucket. Material PDFs and student submissions.
         *
         * Never gets a custom domain and never becomes public. Everything here
         * leaves through a signed URL or a controller that authorised the
         * caller first. Deliberately has no 'url' key — PrivateFile has no
         * url() method, and adding one here would be the first step toward
         * exposing student work.
         */
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'throw' => false,
        ],

        /*
         * PUBLIC bucket. Banners, announcement images, inline editor images,
         * section videos — assets meant to be world-readable.
         *
         * A SEPARATE bucket, not a prefix in the one above. This bucket gets a
         * public custom domain so Cloudflare can cache it (and so video is
         * served from a Cloudflare service, which is what their CDN terms
         * require). Putting a public domain on a bucket that also held
         * submissions would publish every student's work at a guessable-shaped
         * URL.
         *
         * R2_PUBLIC_URL is that custom domain and is REQUIRED. Without it the
         * S3 driver falls back to the API endpoint, which needs SigV4 auth —
         * so every image silently 403s. See PublicFile::url().
         */
        'r2_public' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_PUBLIC_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'url' => env('R2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            'visibility' => 'public',
            'throw' => false,
        ],

        /*
         * BACKUP bucket, with its own access key. backup:run writes the
         * nightly database dump and a copy of every uploaded file here.
         *
         * Separate on purpose: if the site's R2 key leaks or a bug deletes
         * files, this key isn't on the same line, so the backups survive.
         * Its token should be able to reach this bucket only. Unset (no
         * BACKUP_R2_BUCKET), backup:run falls back to the old place, the
         * backups/ folder of the private bucket, and copies no files.
         */
        'backup' => [
            'driver' => 's3',
            'key' => env('BACKUP_R2_ACCESS_KEY_ID'),
            'secret' => env('BACKUP_R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('BACKUP_R2_BUCKET'),
            'endpoint' => env('BACKUP_R2_ENDPOINT', env('R2_ENDPOINT')),
            'use_path_style_endpoint' => true,
            'throw' => true,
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
