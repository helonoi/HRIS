<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use SensitiveParameter;

/** Menambah karyawan, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveEmployee
{
    private const array NUMBERS = ['nik', 'bpjs_health_number', 'bpjs_employment_number', 'passport_number', 'residence_permit_number', 'npwp_number'];

    /** Data polos yang ikut menentukan nomor mana yang wajib, beserta pesan bila salah format. */
    private const array DETAILS = [
        'nationality' => 'Kewarganegaraan harus kode negara dua huruf besar, misalnya ID.',
        'residence_permit_expires_on' => 'Tanggal berakhir izin tinggal harus ditulis seperti 2027-01-31.',
    ];

    /** Kelengkapan diperiksa CHECK di database, supaya aturannya hanya ada di satu tempat. */
    private const array INCOMPLETE = [
        'employees_nationality_required_check' => 'Kewarganegaraan wajib diisi.',
        'employees_citizen_nik_check' => 'NIK wajib diisi untuk WNI.',
        'employees_foreigner_documents_check' => 'Nomor paspor, nomor izin tinggal, dan tanggal berakhirnya wajib diisi untuk WNA.',
    ];

    /**
     * Data identitas yang tidak disebut di $numbers tidak berubah. Null atau teks kosong mengosongkannya, lalu
     * kelengkapannya diperiksa. Nomor lama tidak ikut terhapus saat kewarganegaraannya berubah.
     *
     * @param  User|null  $user  null melepas akun login. Sengaja wajib ditulis, supaya akun tidak terlepas karena lupa.
     * @param  array{nik?: ?string, bpjs_health_number?: ?string, bpjs_employment_number?: ?string, passport_number?: ?string, residence_permit_number?: ?string, npwp_number?: ?string, nationality?: ?string, residence_permit_expires_on?: ?string}  $numbers
     *
     * @throws NameRejected Nomor induk atau nama ditolak NameCleaner.
     * @throws EmployeeRejected Salah satu nomor atau akun login sudah dipakai karyawan lain, data identitasnya salah format atau belum lengkap, NPWP-nya sama dengan NIK, atau nomor induknya tampak seperti NIK.
     */
    public function handle(#[SensitiveParameter] string $employeeNumber, #[SensitiveParameter] string $name, ?User $user, Employee $employee = new Employee, #[SensitiveParameter] array $numbers = []): Employee
    {
        // Kolom yang tidak ada baru ditolak database setelah nomor polosnya terkirim ke sana.
        if (array_diff_key($numbers, array_flip(self::NUMBERS), self::DETAILS) !== []) {
            throw new LogicException('Data identitas yang bisa disimpan hanya '.implode(', ', [...self::NUMBERS, ...array_keys(self::DETAILS)]).'.');
        }

        // Diperiksa sebelum dikirim, karena nomor yang salah kolom akan terkirim polos ke database.
        foreach (array_intersect_key($numbers, self::DETAILS) as $column => $value) {
            $numbers[$column] = self::detail($column, $value);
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

        if (self::npwpEqualsNik($employee)) {
            throw new EmployeeRejected('NPWP ini sama dengan NIK. Kosongkan NPWP-nya, karena NIK sudah berlaku sebagai NPWP.');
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
                'employees_passport_number_index_unique' => new EmployeeRejected('Nomor paspor ini sudah dipakai.'),
                'employees_npwp_number_index_unique' => new EmployeeRejected('NPWP ini sudah dipakai.'),
                default => $exception,
            };
        } catch (QueryException $exception) {
            // 23514 adalah pelanggaran CHECK. Laravel tidak menyediakan nama constraint-nya seperti untuk index unik.
            preg_match('/constraint "(\w+)"/', $exception->getCode() === '23514' ? $exception->getMessage() : '', $match);
            $message = self::INCOMPLETE[$match[1] ?? ''] ?? null;

            throw $message === null ? $exception : new EmployeeRejected($message);
        }

        return $employee;
    }

    /** @throws EmployeeRejected */
    private static function detail(string $column, #[SensitiveParameter] mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : $value;

        if ($text === null || $text === '') {
            return null;
        }

        $valid = is_string($text) && ($column === 'nationality'
            ? preg_match('/\A[A-Z]{2}\z/', $text) === 1
            : preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $text, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1]));

        return $valid ? $text : throw new EmployeeRejected(self::DETAILS[$column]);
    }

    /**
     * Tidak dijaga CHECK, karena index tiap jenis nomor berbeda. Nomor yang tidak ikut berubah dibandingkan lewat
     * index-nya, tanpa dibuka, supaya karyawan yang ciphertext lamanya rusak tetap bisa diubah. NPWP 15 digit tidak
     * mungkin sama, karena bentuk 16 digitnya berawalan nol, sedangkan NIK tidak pernah.
     */
    private static function npwpEqualsNik(Employee $employee): bool
    {
        [$changed, $other] = match (true) {
            $employee->isDirty('nik') => [EncryptedColumn::searchIndex($employee, 'npwp_number', $employee->getAttribute('nik')), $employee->getAttribute('npwp_number_index')],
            $employee->isDirty('npwp_number') => [EncryptedColumn::searchIndex($employee, 'nik', $employee->getAttribute('npwp_number')), $employee->getAttribute('nik_index')],
            default => [null, null],
        };

        return $changed !== null && $changed === $other;
    }
}
