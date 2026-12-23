<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Exceptions\NameRejected;
use Illuminate\Support\Str;

/** Merapikan nama sebelum disimpan. Internal modul Organization. */
final class NameCleaner
{
    /**
     * Membuang spasi dan karakter tak terlihat di awal dan akhir. Daftarnya sama dengan CHECK di migrasi.
     *
     * @throws NameRejected Nama kosong.
     */
    public static function clean(string $name): string
    {
        $clean = Str::trim($name);

        return $clean !== '' ? $clean : throw new NameRejected('Nama tidak boleh kosong.');
    }
}
