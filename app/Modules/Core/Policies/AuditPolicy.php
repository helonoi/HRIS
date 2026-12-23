<?php

declare(strict_types=1);

namespace App\Modules\Core\Policies;

/** Menolak semua aksi, sampai halaman riwayat dibuat. Internal modul Core. */
final class AuditPolicy
{
    public function before(): false
    {
        return false;
    }
}
