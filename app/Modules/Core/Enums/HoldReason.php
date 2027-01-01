<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

/**
 * Alasan data seorang karyawan ditahan. Daftar tetap, karena teks bebas bisa memuat nama atau data kesehatan. Kodenya
 * juga dibatasi CHECK di tabel `retention_holds`, jadi pilihan baru butuh migrasi.
 */
enum HoldReason: string
{
    /** Dari perundingan bipartit dan mediasi sampai Pengadilan Hubungan Industrial. */
    case IndustrialDispute = 'industrial_dispute';

    /** Perkara lain. Perdata dan pidana sengaja tidak dibedakan. */
    case CourtCase = 'court_case';

    /** Misalnya oleh kepolisian, kantor pajak, BPJS, atau pengawas ketenagakerjaan. */
    case GovernmentInspection = 'government_inspection';

    /** Karyawan atau mantan karyawan meminta datanya tidak dihapus dulu, karena sedang atau akan berperkara. */
    case EmployeeRequest = 'employee_request';

    public function label(): string
    {
        return match ($this) {
            self::IndustrialDispute => 'Perselisihan hubungan industrial',
            self::CourtCase => 'Perkara di pengadilan',
            self::GovernmentInspection => 'Pemeriksaan instansi pemerintah',
            self::EmployeeRequest => 'Permintaan karyawan untuk kepentingan hukumnya',
        };
    }
}
