<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Jenis data yang masa simpannya bisa diatur. Tidak dipakai langsung: class jenis data memakai interface turunannya yang
 * menyebut cara menghapusnya, misalnya RetainedData.
 */
interface RetentionType
{
    /** Kode tetap, misalnya `karyawan.identitas`. Masa simpannya dicatat dengan kode ini, jadi jangan diganti. */
    public function type(): string;

    /** Nama untuk layar, email, dan berita acara. */
    public function label(): string;

    /** Sejak kapan masa simpannya dihitung, misalnya `sejak karyawan keluar`. Tampil di samping angka masa simpannya. */
    public function startDescription(): string;
}
