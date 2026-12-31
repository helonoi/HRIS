<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Services\DatabaseUserAccounts;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;

/**
 * Mengubah akun login dari modul lain. Panggil di dalam transaksi yang mengubah datanya, supaya keduanya batal bersama
 * bila pencatatannya gagal. Layanan ini tidak memeriksa hak akses.
 */
#[Bind(DatabaseUserAccounts::class)]
interface UserAccounts
{
    /** Menutup akun saat itu juga, sama dengan `core:tutup-akun`. Hanya `core:buka-akun` yang membukanya lagi. */
    public function close(int $userId): void;

    /**
     * Mencabut semua peran. Pemberiannya lagi keputusan system admin.
     *
     * @return bool False bila akunnya memang tidak punya peran.
     */
    public function revokeRoles(int $userId): bool;

    /**
     * Mencatat di `audits` bahwa akun ini tertutup atau terbuka karena status kerja pemiliknya. Hanya mencatat: yang
     * menutupnya riwayat penempatan, lewat EmployeeAccounts milik modul Organization.
     *
     * @param  DateTimeInterface  $effectiveFrom  Hari pertama keadaan itu berlaku. Yang tercatat hanya tanggalnya.
     */
    public function recordEmployeeAccess(int $userId, bool $open, DateTimeInterface $effectiveFrom): void;
}
