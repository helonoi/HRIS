<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Enums\SystemRole;

/** Peran yang sedang dipakai pelaku tidak bisa ia ubah sendiri, dan peran di SystemRole hanya diatur dari kode. */
final class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Role');
    }

    public function view(User $user, Role $role): bool
    {
        return $user->can('View:Role');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Role');
    }

    public function update(User $user, Role $role): bool
    {
        return $user->can('Update:Role') && $this->isChangeable($user, $role);
    }

    public function delete(User $user, Role $role): bool
    {
        return $user->can('Delete:Role') && $this->isChangeable($user, $role);
    }

    /** Hapus massal di Filament tidak memeriksa peran satu per satu. */
    public function deleteAny(): bool
    {
        return false;
    }

    private function isChangeable(User $user, Role $role): bool
    {
        // Ditanyakan ke database, karena relasi yang sudah dimuat bisa basi.
        return SystemRole::tryFrom($role->name) === null && $user->roles()->whereKey($role->getKey())->doesntExist();
    }
}
