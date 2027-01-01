<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Policies;

/**
 * Menolak semua aksi, karena izinnya baru diisi saat halamannya dibuat. Aksi yang tidak
 * tercantum di sini juga ditolak Gate. update() dan delete() harus tetap menolak setelah itu, karena
 * riwayat status hanya dibatalkan. Internal modul Payroll.
 */
final class TaxIdentityRecordPolicy
{
    public function viewAny(): bool
    {
        return false;
    }

    public function view(): bool
    {
        return false;
    }

    public function create(): bool
    {
        return false;
    }

    public function update(): bool
    {
        return false;
    }

    public function delete(): bool
    {
        return false;
    }
}
