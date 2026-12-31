<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/** Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Menonaktifkan memakai izin mengubah. Internal modul Organization. */
final class JobGradePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:JobGrade');
    }

    public function view(User $user): bool
    {
        return $user->can('View:JobGrade');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:JobGrade');
    }

    public function update(User $user): bool
    {
        return $user->can('Update:JobGrade');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete:JobGrade');
    }
}
