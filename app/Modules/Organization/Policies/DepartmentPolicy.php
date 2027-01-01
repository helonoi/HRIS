<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/** Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Menonaktifkan memakai izin mengubah. Internal modul Organization. */
final class DepartmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Department');
    }

    public function view(User $user): bool
    {
        return $user->can('View:Department');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Department');
    }

    public function update(User $user): bool
    {
        return $user->can('Update:Department');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete:Department');
    }
}
