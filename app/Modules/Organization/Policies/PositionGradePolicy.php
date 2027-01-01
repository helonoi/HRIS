<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/**
 * Memakai izin jabatan, karena riwayat golongan tidak punya halaman sendiri: terlihat di halaman ubah jabatan.
 * update() dan delete() tetap menolak, karena riwayatnya hanya dibatalkan. Internal modul Organization.
 */
final class PositionGradePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Position');
    }

    public function view(User $user): bool
    {
        return $user->can('View:Position');
    }

    public function create(User $user): bool
    {
        return $user->can('Update:Position');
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
