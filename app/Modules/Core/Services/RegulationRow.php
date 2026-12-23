<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

/**
 * Satu baris parameter regulasi yang sudah lolos RegulationRowParser. Internal modul Core.
 *
 * Nama property sama dengan nama kolom di file data. Angka tetap teks desimal dan tanggal tetap
 * teks YYYY-MM-DD, persis seperti di file.
 */
final readonly class RegulationRow
{
    /**
     * @param  non-empty-list<string>  $diverifikasi_oleh
     */
    public function __construct(
        public string $kode,
        public ?string $parameter,
        public ?string $kategori,
        public string $nilai,
        public string $satuan,
        public ?string $batas_bawah,
        public ?string $batas_atas,
        public ?string $satuan_batas,
        public string $berlaku_sejak,
        public ?string $berlaku_sampai,
        public string $dasar_hukum,
        public ?string $sumber,
        public array $diverifikasi_oleh,
        public string $tanggal_verifikasi,
    ) {}
}
