<?php

/*
 * Kunci data pribadi seperti NIK, terpisah dari APP_KEY dan FILES_KEY. Bentuknya `base64:` ditambah
 * 32 byte acak, hasil `php artisan key:generate --show`. Isinya baru diperiksa PiiKeys saat dipakai,
 * supaya aplikasi tetap menyala selama kuncinya belum diisi.
 */
return [

    'key' => env('PII_KEY'),

    // Dipisah koma, hanya untuk membaca. Tidak dipecah di sini, supaya potongan kosong ditolak.
    'previous_keys' => env('PII_PREVIOUS_KEYS'),

    // Bila diganti, semua blind index yang tersimpan harus dihitung ulang.
    'index_key' => env('PII_INDEX_KEY'),

];
