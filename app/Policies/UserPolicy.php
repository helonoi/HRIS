<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Satu-satunya yang bisa diubah lewat panel adalah peran, dan bukan peran sendiri. Method tanpa parameter tidak
 * dibuatkan izinnya oleh core:sinkron-izin.
 */
final class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:User');
    }

    public function view(User $user, User $target): bool
    {
        return $user->can('View:User');
    }

    public function update(User $user, User $target): bool
    {
        return $user->can('Update:User') && ! $user->is($target);
    }

    /** Pengelola akun yang bisa membuat akun atau mengganti datanya bisa mengambil alih akun orang lain. */
    public function create(): bool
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
