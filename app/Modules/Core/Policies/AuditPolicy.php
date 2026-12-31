<?php

declare(strict_types=1);

namespace App\Modules\Core\Policies;

use App\Models\User;

/**
 * Riwayat hanya bisa dibaca. Izinnya tidak termasuk izin system admin. Method tanpa parameter tidak dibuatkan izinnya
 * oleh core:sinkron-izin, dan aksi yang tidak tercantum juga ditolak Gate. Internal modul Core.
 */
final class AuditPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Audit');
    }

    public function view(User $user): bool
    {
        return $user->can('View:Audit');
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

    public function deleteAny(): bool
    {
        return false;
    }
}
