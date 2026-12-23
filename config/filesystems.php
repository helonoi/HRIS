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

    'default' => env('FILESYSTEM_DISK', 'local'),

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
            // Bila menyala, Laravel mendaftarkan route /storage yang mengirim isi disk ini.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Berkas terenkripsi milik modul Core. Sengaja tanpa `serve` dan `url`: isinya hanya boleh
        // keluar lewat controller yang memeriksa hak akses. Kegagalannya selalu berupa exception.
        'berkas' => [
            'driver' => 'local',
            'root' => storage_path('app/berkas'),
            'throw' => true,
        ],

        'public' => [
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
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Kunci Enkripsi Berkas
    |--------------------------------------------------------------------------
    |
    | Dipakai layanan berkas di modul Core, terpisah dari APP_KEY. Bentuk tiap
    | kunci sama dengan APP_KEY, dan kunci lama dipisah koma. Nilainya sengaja
    | belum diperiksa di sini, supaya kunci yang salah hanya menggagalkan
    | simpan dan buka berkas.
    |
    */

    'encryption' => [
        'key' => env('FILES_KEY'),
        'previous_keys' => env('FILES_PREVIOUS_KEYS'),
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
