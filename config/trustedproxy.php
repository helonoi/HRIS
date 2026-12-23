<?php

/*
 * Alamat reverse proxy yang dipercaya, dari TRUSTED_PROXIES. Hanya dari alamat ini header
 * X-Forwarded-For dipakai sebagai IP pengguna di access_logs dan audits, dan catatan yang salah di
 * sana tidak bisa diperbaiki. Entri yang ditolak menghentikan aplikasi di bootstrap/app.php.
 */
$proxies = [];
$rejectedPositions = [];

foreach (explode(',', (string) env('TRUSTED_PROXIES')) as $index => $entry) {
    $entry = trim($entry);

    if ($entry === '') {
        continue;
    }

    [$ip, $prefix] = [...explode('/', $entry, 2), null];
    $longestPrefix = str_contains($ip, ':') ? 128 : 32;

    // Daftar izin, bukan daftar larangan: "siapa saja" punya banyak ejaan (*, REMOTE_ADDR, 10.0.0.1/0,
    // 0.0.0.0/00), sedangkan Symfony mengabaikan salah ketik dan nama host tanpa pesan.
    $isValid = filter_var($ip, FILTER_VALIDATE_IP) !== false
        && ($prefix === null || (ctype_digit($prefix) && (int) $prefix >= 1 && (int) $prefix <= $longestPrefix));

    if ($isValid) {
        $proxies[] = $entry;
    } else {
        $rejectedPositions[] = $index + 1;
    }
}

return [

    // Kosong berarti [], bukan null: dengan null, Laravel memercayai semua proxy di Laravel Cloud, Forge, dan Vapor.
    'proxies' => $proxies,

    'rejected_positions' => $rejectedPositions,

];
