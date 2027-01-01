<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/** Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Menonaktifkan memakai izin mengubah. Internal modul Organization. */
final class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Branch');
    }

    public function view(User $user): bool
    {
        return $user->can('View:Branch');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Branch');
    }

    public function update(User $user): bool
    {
        return $user->can('Update:Branch');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete:Branch');
    }
}
