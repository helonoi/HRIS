<?php

declare(strict_types=1);

namespace App\Modules\Core\Policies;

/**
 * Menolak semua aksi, karena belum ada halaman yang membuka catatan akses. Aksi yang tidak
 * tercantum di sini juga ditolak Gate. Internal modul Core.
 */
final class AccessLogPolicy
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
