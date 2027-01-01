<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

/**
 * Menolak semua aksi, karena penanda tidak punya halaman sendiri: diganti di halaman departemen, dengan izin
 * departemen. Aksi yang tidak tercantum di sini juga ditolak Gate. Internal modul Organization.
 */
final class LegalEntityDepartmentPolicy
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
