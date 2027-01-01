<?php

declare(strict_types=1);

namespace App\Modules\Core\Policies;

use App\Models\User;

/**
 * Masa simpan hanya bisa dilihat dan ditambah. Izinnya tidak termasuk izin system admin. Method tanpa parameter tidak
 * dibuatkan izinnya oleh core:sinkron-izin, dan aksi yang tidak tercantum juga ditolak Gate. Internal modul Core.
 */
final class RetentionPeriodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:RetentionPeriod');
    }

    public function view(): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return $user->can('Create:RetentionPeriod');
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
