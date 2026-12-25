<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use SensitiveParameter;

/** Menambah karyawan, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveEmployee
{
    private const array NUMBERS = ['nik', 'bpjs_health_number', 'bpjs_employment_number'];

    /**
     * Nomor identitas yang tidak disebut di $numbers tidak berubah. Null atau teks kosong mengosongkannya.
     *
     * @param  User|null  $user  null melepas akun login. Sengaja wajib ditulis, supaya akun tidak terlepas karena lupa.
     * @param  array{nik?: ?string, bpjs_health_number?: ?string, bpjs_employment_number?: ?string}  $numbers
     *
     * @throws NameRejected Nomor induk atau nama ditolak NameCleaner.
     * @throws EmployeeRejected Salah satu nomor atau akun login sudah dipakai karyawan lain, nomor identitasnya salah format, atau nomor induknya tampak seperti NIK.
     */
    public function handle(#[SensitiveParameter] string $employeeNumber, #[SensitiveParameter] string $name, ?User $user, Employee $employee = new Employee, #[SensitiveParameter] array $numbers = []): Employee
    {
        // Kolom yang tidak ada baru ditolak database setelah nomor polosnya terkirim ke sana.
        if (array_diff_key($numbers, array_flip(self::NUMBERS)) !== []) {
            throw new LogicException('Nomor identitas yang bisa disimpan hanya '.implode(', ', self::NUMBERS).'.');
        }

        $employeeNumber = NameCleaner::clean($employeeNumber, 'Nomor induk');

        // NIK yang salah kolom akan tersimpan polos di `employees` dan `audits`. Selain spasi, titik, dan tanda
        // hubung, semua karakter di luar ASCII ikut diabaikan, supaya jenis spasi dan tanda hubung lain tidak lolos.
        if (preg_match('/^[0-9]{16}$/D', (string) preg_replace('#[^!-,/-~]+#', '', $employeeNumber)) === 1) {
            throw new EmployeeRejected('Nomor induk ini tampak seperti NIK. Isi NIK di kolomnya sendiri.');
        }

        $employee->employee_number = $employeeNumber;
        $employee->name = NameCleaner::clean($name);
        $employee->user()->associate($user);

        try {
            $employee->forceFill($numbers);
        } catch (InvalidSensitiveValue $exception) {
            // Exception aslinya tidak disertakan, karena jejaknya bisa memuat nomornya. Pesannya tidak.
            throw new EmployeeRejected($exception->getMessage());
        }

        try {
            $employee->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakainya di antaranya.
            throw match ($exception->index) {
                'employees_employee_number_unique' => new EmployeeRejected('Nomor induk ini sudah dipakai.'),
                'employees_user_id_unique' => new EmployeeRejected('Akun login ini sudah terhubung ke karyawan lain.'),
                'employees_nik_index_unique' => new EmployeeRejected('NIK ini sudah dipakai.'),
                'employees_bpjs_health_number_index_unique' => new EmployeeRejected('Nomor BPJS Kesehatan ini sudah dipakai.'),
                'employees_bpjs_employment_number_index_unique' => new EmployeeRejected('Nomor BPJS Ketenagakerjaan ini sudah dipakai.'),
                default => $exception,
            };
        }

        return $employee;
    }
}
