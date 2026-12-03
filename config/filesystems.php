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
    | Documents Disk
    |--------------------------------------------------------------------------
    | WHERE STUDENT/ADMISSION DOCUMENT UPLOADS LIVE, AND HOW TO GET THEIR URL:
    | this one value is read by both DocumentService (StudentDocument) and
    | ApplicationService (ApplicationDocument) for every upload/delete —
    | never a hardcoded disk name — so switching storage backends never
    | needs a second code change.
    |   - 'local' (default, no external account needed): files sit on this
    |     server's own disk. There is no public URL for these — the only way
    |     to fetch one is this app's own authenticated download route
    |     (GET /documents/:id/download or
    |     GET /admissions/applications/:id/documents/:docId/download).
    |     DocumentService::urlFor() / ApplicationService::urlFor() build
    |     that route URL automatically.
    |   - 'cloudinary' (set DOCUMENTS_DISK=cloudinary + CLOUDINARY_URL below):
    |     files upload straight to Cloudinary and the real, permanent,
    |     publicly-fetchable Cloudinary URL (https://res.cloudinary.com/...)
    |     is captured at upload time and saved directly into the document's
    |     file_path column. urlFor() detects this (the value already starts
    |     with "http") and returns it as-is — no extra API call, no auth
    |     header needed to fetch it, works straight in an <img src> or
    |     <a href>. THIS is the URL to hand the frontend.
    */
    'documents' => env('DOCUMENTS_DISK', 'local'),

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
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        // Registered by cloudinary-labs/cloudinary-laravel's service provider
        // (Storage::extend('cloudinary', ...)) — this entry just needs to
        // exist so Storage::disk('cloudinary') can resolve a driver name to
        // it. Actual uploads go through the cloudinary() helper directly
        // (see DocumentService/ApplicationService), not through this disk,
        // since that helper's upload() response hands back the real
        // secure_url for free — this is here for completeness/parity with
        // the package's own documented usage, not load-bearing today.
        'cloudinary' => [
            'driver' => 'cloudinary',
        ],

        // Instance reset (proposal, 2026-10-05) §7 — the pre-run database
        // backup and the files moved aside from a cleared table (never
        // unlinked outright, so a restore from backupRef can bring them
        // back). Deliberately private: never storage/app/public or any
        // other web-served path, since a backup holds the template's
        // gateway secrets, bank details and personal data.
        'instance_reset_backups' => [
            'driver' => 'local',
            'root' => storage_path('app/instance-reset'),
            'throw' => false,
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
