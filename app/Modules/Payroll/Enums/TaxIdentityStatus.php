<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Enums;

use App\Modules\Organization\Contracts\IdentityPresence;

/**
 * Status identitas pajak karyawan, dengan sikap hitungan pajaknya. Nilainya disimpan di `tax_identity_records.status` dan
 * dijaga CHECK di database, kecuali Unchecked. Sikapnya mengikuti issue #215 dan masih menunggu pemeriksaan akuntan.
 * Internal modul Payroll.
 */
enum TaxIdentityStatus: string
{
    /** NIK sudah valid dan terdaftar di Coretax: tarif biasa (PENG-6/PJ.09/2024 poin 7). */
    case RegisteredNik = 'registered_nik';

    /** Memakai NPWP sendiri, bukan NIK: tarif biasa (UU PPh Pasal 21 ayat (5a)). */
    case OwnNpwp = 'own_npwp';

    /**
     * Belum punya NPWP, atau NIK tidak valid: tarif lebih tinggi (UU PPh Pasal 21 ayat (5a)). NIK yang valid di Dukcapil
     * tetapi belum terdaftar di Coretax termasuk di sini.
     */
    case NoValidIdentity = 'no_valid_identity';

    /** Subjek pajak luar negeri: dipotong PPh 26, bukan PPh 21 (PMK 168/2023 Pasal 14, PER-23/PJ/2025). */
    case ForeignTaxSubject = 'foreign_tax_subject';

    /** Belum diperiksa: hitungannya berhenti, dan HR diminta memeriksa. Hanya hasil baca, jadi tidak pernah dicatat. */
    case Unchecked = 'unchecked';

    /** Nomor yang disyaratkan status ini tetapi kosong di data karyawannya, atau null bila statusnya cocok dengan datanya. */
    public function missingNumber(IdentityPresence $identity): ?string
    {
        return match ($this) {
            self::RegisteredNik => $identity->hasNik ? null : 'NIK',
            self::OwnNpwp => $identity->hasNpwp ? null : 'NPWP',
            self::NoValidIdentity, self::ForeignTaxSubject, self::Unchecked => null,
        };
    }
}
