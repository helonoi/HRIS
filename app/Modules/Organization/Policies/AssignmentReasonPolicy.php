<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/** Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Menonaktifkan memakai izin mengubah. Internal modul Organization. */
final class AssignmentReasonPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:AssignmentReason');
    }

    public function view(User $user): bool
    {
        return $user->can('View:AssignmentReason');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:AssignmentReason');
    }

    public function update(User $user): bool
    {
        return $user->can('Update:AssignmentReason');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete:AssignmentReason');
    }
}
