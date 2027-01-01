<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use DateTimeInterface;

/**
 * Satu jenis data yang punya masa simpan. Modul pemilik datanya menulis satu class per jenis di folder Services/, dan
 * Core menemukannya sendiri. Di folder lain class itu tidak ditemukan.
 */
interface RetainedData
{
    /** Kode tetap, misalnya `karyawan.identitas`. Masa simpannya dicatat dengan kode ini, jadi jangan diganti. */
    public function type(): string;

    /** Nama untuk layar, email, dan berita acara. */
    public function label(): string;

    /**
     * Data yang masa simpannya mulai sebelum tanggal itu, tidak termasuk tanggalnya. Batas akhirnya dihitung Core satu
     * per satu, jadi yang dikembalikan boleh belum habis masa simpannya. Yang sudah terhapus tidak perlu disertakan.
     *
     * @return iterable<RetainedRecord>
     */
    public function startedBefore(DateTimeInterface $date): iterable;

    /** Menghapus satu data, di dalam transaksi pemanggil. Aman diulang: yang sudah terhapus tidak menjadi galat. */
    public function erase(int $id): void;

    /** True hanya bila isinya benar-benar sudah tidak ada. Isi berkas, misalnya, baru dibuang beberapa saat setelah dihapus. */
    public function isErased(int $id): bool;
}
