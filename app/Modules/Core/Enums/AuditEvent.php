<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

/**
 * Nama kejadian di `audits.event`, selain yang ditulis AuditsSafely sendiri: `created`, `updated`,
 * `deleted`, `restored`, `attach`, `detach`, dan `sync`. Catatan lama tidak bisa diubah, jadi nilai yang
 * sudah dipakai tidak boleh diganti. Kejadian baru ditambahkan di sini.
 */
enum AuditEvent: string
{
    case PasswordChanged = 'password_diganti';

    /** Password yang sama di-hash ulang saat login, karena pengaturan hash berubah. */
    case PasswordRehashed = 'password_dihash_ulang';

    /** Juga saat rahasia yang sudah terpasang diganti dengan yang baru. */
    case AppAuthenticationInstalled = 'login_dua_langkah_dipasang';

    case AppAuthenticationRemoved = 'login_dua_langkah_dicabut';

    /**
     * Dicabut lewat core:reset-dua-langkah karena pemiliknya kehilangan HP. Alasan dan ID pelaku menurut pengakuannya
     * ikut tercatat. Pencabutan dan pergantian passwordnya tetap tercatat sendiri-sendiri.
     */
    case AppAuthenticationReset = 'login_dua_langkah_direset';

    /** Kode dibuat, saat login dua langkah dipasang maupun saat dibuat ulang. */
    case RecoveryCodesCreated = 'kode_pemulihan_dibuat';

    case RecoveryCodeUsed = 'kode_pemulihan_dipakai';

    /** Semua kode dihapus, padahal login dua langkah masih terpasang. */
    case RecoveryCodesRemoved = 'kode_pemulihan_dihapus';

    /** Peran pengguna ditambah atau dicabut. Nama peran lama dan barunya ikut tercatat. */
    case RolesChanged = 'peran_diganti';

    /** Izin sebuah peran ditambah atau dicabut. Nama izin yang ditambah dan dicabut ikut tercatat. */
    case RolePermissionsChanged = 'izin_peran_diganti';

    /** Akun login ditutup, sehingga tidak bisa masuk dan sesinya berhenti. Perannya tidak berubah. */
    case AccountClosed = 'akun_ditutup';

    case AccountOpened = 'akun_dibuka';

    /**
     * Pemiliknya keluar atau batal bergabung, jadi akunnya tertutup mulai tanggal di `berlaku_mulai`, yang bisa belum
     * tiba. Terpisah dari AccountClosed, yang hanya dibuka lagi lewat perintah.
     */
    case EmployeeAccessClosed = 'akses_karyawan_ditutup';

    /** Keluarnya dibatalkan, atau ia masuk lagi. Akun yang juga ditutup lewat perintah tetap tertutup. */
    case EmployeeAccessOpened = 'akses_karyawan_dibuka';
}
