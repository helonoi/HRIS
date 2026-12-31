<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Yang bisa diubah lewat panel hanya peran dan terbuka atau tertutupnya akun, dan bukan milik sendiri. Method tanpa
 * parameter tidak dibuatkan izinnya oleh core:sinkron-izin.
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

    /** Menutup dan membuka akun login. */
    public function switchAccount(User $user, User $target): bool
    {
        return $user->can('SwitchAccount:User') && ! $user->is($target);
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
