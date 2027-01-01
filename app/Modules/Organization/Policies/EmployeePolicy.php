<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;

/**
 * Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Method tanpa parameter tidak dibuatkan izinnya,
 * karena halamannya belum ada. Siapa saja yang terlihat ditentukan EmployeeDirectory. Internal modul Organization.
 */
final class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Employee');
    }

    /** Melihat semua karyawan, misalnya untuk HR. Tanpa izin ini yang terlihat hanya bawahannya sendiri. */
    public function viewAll(User $user): bool
    {
        return $user->can('ViewAll:Employee');
    }

    public function view(): bool
    {
        return false;
    }

    public function create(): bool
    {
        return false;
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
