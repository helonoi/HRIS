<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Services\DatabaseUserAccounts;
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
}
