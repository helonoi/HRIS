<?php

declare(strict_types=1);

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\EmployeeDirectory;

/**
 * Izinnya dibuat `core:sinkron-izin` dan diberikan lewat halaman peran. Method tanpa parameter tidak dibuatkan izinnya,
 * karena halamannya belum ada. Siapa saja yang terlihat ditentukan EmployeeDirectory. Internal modul Organization.
 */
final readonly class EmployeePolicy
{
    public function __construct(private EmployeeDirectory $directory) {}

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Employee');
    }

    /** Melihat semua karyawan, misalnya untuk HR. Tanpa izin ini yang terlihat hanya bawahannya sendiri. */
    public function viewAll(User $user): bool
    {
        return $user->can('ViewAll:Employee');
    }

    /** @param  Employee|null  $employee  Null berarti hanya memeriksa izinnya, bukan apakah karyawan tertentu terlihat. */
    public function view(User $user, ?Employee $employee = null): bool
    {
        return $user->can('View:Employee') && ($employee === null || $this->directory->includes($user, $employee));
    }

    /** Menampilkan NIK dan data pribadi lain yang disamarkan. Hanya untuk karyawan yang halamannya boleh dibuka. */
    public function reveal(User $user, ?Employee $employee = null): bool
    {
        return $user->can('Reveal:Employee') && $this->view($user, $employee);
    }

    /** Menambah karyawan. Atasan yang bisa dipilih tetap hanya yang terlihat oleh penggunanya. */
    public function create(User $user): bool
    {
        return $user->can('Create:Employee');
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
