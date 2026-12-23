<?php

use App\Modules\Core\Models\Audit;
use App\Modules\Core\Services\AuditWriter;
use OwenIt\Auditing\Resolvers\UserResolver;

/*
 * Catatan audit (owen-it/laravel-auditing). Sengaja tanpa pilihan lewat .env: bawaan paketnya
 * membaca AUDITING_ENABLED, sehingga audit bisa mati tanpa ada yang sadar.
 */
return [

    'enabled' => true,

    // Model ini menolak penulisan dari luar AuditWriter, termasuk dari driver bawaan paket.
    'implementation' => Audit::class,
    'driver' => AuditWriter::class,

    'drivers' => [
        'database' => ['table' => 'audits', 'connection' => null],
    ],

    'user' => [
        'morph_prefix' => 'user',
        'guards' => ['web'],
        'resolver' => UserResolver::class,
    ],

    // Resolver bawaan mencatat URL lengkap dan argumen artisan. AuditWriter mengisi kolomnya sendiri.
    'resolvers' => [],

    'events' => ['created', 'updated', 'deleted', 'restored'],

    // AuditWriter yang memutuskan baris kosong mana yang dilewati, karena sebuah kejadian boleh tanpa nilai.
    'empty_values' => true,

    // Di atas nol, paket menghapus catatan lama, dan trigger di tabel audits menolaknya.
    'threshold' => 0,

    // Isi job antrean bisa memuat data pribadi.
    'queue' => ['enable' => false],

    'console' => true,

];
