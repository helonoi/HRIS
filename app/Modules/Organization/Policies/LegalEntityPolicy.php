<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/** Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Menonaktifkan memakai izin mengubah. Internal modul Organization. */
final class LegalEntityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:LegalEntity');
    }

    public function view(User $user): bool
    {
        return $user->can('View:LegalEntity');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:LegalEntity');
    }

    public function update(User $user): bool
    {
        return $user->can('Update:LegalEntity');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete:LegalEntity');
    }
}
