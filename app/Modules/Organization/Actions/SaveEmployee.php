<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;
use SensitiveParameter;

/** Menambah karyawan, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveEmployee
{
    /**
     * @param  User|null  $user  null melepas akun login. Sengaja wajib ditulis, supaya akun tidak terlepas karena lupa.
     *
     * @throws NameRejected Nomor induk atau nama ditolak NameCleaner.
     * @throws EmployeeRejected Nomor induk atau akun login sudah dipakai karyawan lain.
     */
    public function handle(string $employeeNumber, #[SensitiveParameter] string $name, ?User $user, Employee $employee = new Employee): Employee
    {
        $employee->employee_number = NameCleaner::clean($employeeNumber, 'Nomor induk');
        $employee->name = NameCleaner::clean($name);
        $employee->user()->associate($user);

        try {
            $employee->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakainya di antaranya.
            throw match ($exception->index) {
                'employees_employee_number_unique' => new EmployeeRejected('Nomor induk ini sudah dipakai.'),
                'employees_user_id_unique' => new EmployeeRejected('Akun login ini sudah terhubung ke karyawan lain.'),
                default => $exception,
            };
        }

        return $employee;
    }
}
