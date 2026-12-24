<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Exceptions\NameRejected;
use Illuminate\Support\Str;

/** Merapikan nama sebelum disimpan, dengan aturan yang sama seperti CHECK di migrasi. Internal modul Organization. */
final class NameCleaner
{
    private const int MAX_LENGTH = 150;

    /**
     * Membuang spasi dan karakter tak terlihat di awal dan akhir, lalu menyamakan semua jenis spasi yang
     * berderet di tengah menjadi satu spasi biasa. Karakter tanpa lebar di tengah tidak diubah.
     *
     * @throws NameRejected Nama kosong, terlalu panjang, atau tidak bisa disimpan utuh.
     */
    public static function clean(string $name): string
    {
        // Database menolak UTF-8 yang rusak, dan teks sesudah NUL hilang tanpa galat saat dikirim.
        if (! mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0")) {
            throw new NameRejected('Nama memuat karakter yang tidak bisa dibaca.');
        }

        // Karakternya sama dengan Str::squish(), yang tidak dipakai karena menghasilkan null bila spasinya ribuan.
        $clean = (string) preg_replace('/[\s\x{1160}\x{3164}]+/u', ' ', Str::trim($name));

        return match (true) {
            $clean === '' => throw new NameRejected('Nama tidak boleh kosong.'),
            mb_strlen($clean) > self::MAX_LENGTH => throw new NameRejected('Nama paling panjang '.self::MAX_LENGTH.' karakter.'),
            default => $clean,
        };
    }
}
