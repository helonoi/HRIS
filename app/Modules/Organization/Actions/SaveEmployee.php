<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Core\Contracts\UserAccounts;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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

    public function __construct(private UserAccounts $userAccounts) {}

    /**
     * Data identitas yang tidak disebut di $numbers tidak berubah. Null atau teks kosong mengosongkannya, lalu
     * kelengkapannya diperiksa. Nomor lama tidak ikut terhapus saat kewarganegaraannya berubah.
     *
     * @param  User|null  $user  null melepas akun login, yang langsung ditutup, begitu juga bila diganti akun lain. Sengaja
     *                           wajib ditulis, supaya akun tidak terlepas karena lupa.
     * @param  array{nik?: ?string, bpjs_health_number?: ?string, bpjs_employment_number?: ?string, passport_number?: ?string, residence_permit_number?: ?string, npwp_number?: ?string, nationality?: ?string, residence_permit_expires_on?: ?string}  $numbers
     *
     * @throws NameRejected Nomor induk atau nama ditolak NameCleaner.
     * @throws EmployeeRejected Salah satu nomor atau akun login sudah dipakai karyawan lain, data identitasnya salah format atau belum lengkap, NPWP-nya sama dengan NIK-nya, atau nomor induknya tampak seperti NIK.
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
            throw new EmployeeRejected('Nomor induk ini tampak seperti NIK. Isi NIK di kolomnya sendiri.', 'employee_number');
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

        // CHECK di database tidak bisa menjaganya, karena index tiap jenis nomor berbeda. Hanya bila salah satunya
        // berubah, supaya nomor lama yang tidak terbuka tidak menghalangi perubahan data lain.
        if ($employee->isDirty(['nik', 'npwp_number']) && self::usesNikAsNpwp($employee)) {
            throw new EmployeeRejected('NPWP ini sama dengan NIK karyawan ini. Kosongkan NPWP-nya.', 'npwp_number');
        }

        try {
            $this->store($employee);
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakainya di antaranya.
            throw match ($exception->index) {
                'employees_employee_number_unique' => new EmployeeRejected('Nomor induk ini sudah dipakai.', 'employee_number'),
                'employees_user_id_unique' => new EmployeeRejected('Akun login ini sudah terhubung ke karyawan lain.', 'user_id'),
                'employees_nik_index_unique' => new EmployeeRejected('NIK ini sudah dipakai.', 'nik'),
                'employees_bpjs_health_number_index_unique' => new EmployeeRejected('Nomor BPJS Kesehatan ini sudah dipakai.', 'bpjs_health_number'),
                'employees_bpjs_employment_number_index_unique' => new EmployeeRejected('Nomor BPJS Ketenagakerjaan ini sudah dipakai.', 'bpjs_employment_number'),
                'employees_passport_number_index_unique' => new EmployeeRejected('Nomor paspor ini sudah dipakai.', 'passport_number'),
                'employees_npwp_number_index_unique' => new EmployeeRejected('NPWP ini sudah dipakai.', 'npwp_number'),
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

    /** Nomor yang tidak ikut berubah dibandingkan lewat index-nya, tanpa dibuka, supaya yang rusak tidak menghalangi yang lain. */
    private static function usesNikAsNpwp(Employee $employee): bool
    {
        if ($employee->isDirty('nik')) {
            [$index, $other] = [EncryptedColumn::searchIndex($employee, 'npwp_number', $employee->nik), 'npwp_number_index'];
        } else {
            $npwp = $employee->npwp_number;
            [$index, $other] = [EncryptedColumn::searchIndex($employee, 'nik', $npwp === null ? null : SensitiveValue::Npwp->indexForm($npwp)), 'nik_index'];
        }

        return $index !== null && $index === $employee->getAttribute($other);
    }

    /** Menutup akun yang dilepas, supaya tidak menjadi akun tanpa pemilik yang masih terbuka. */
    private function store(Employee $employee): void
    {
        DB::transaction(function () use ($employee): void {
            // Dibaca dari database, karena akun di modelnya bisa sudah basi.
            $previous = $employee->exists ? Employee::query()->whereKey($employee->id)->lock('for no key update')->value('user_id') : null;
            $employee->save();

            if ($previous !== null && $employee->wasChanged('user_id') && $previous !== $employee->user_id) {
                $this->userAccounts->close($previous);
            }
        });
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

        return $valid ? $text : throw new EmployeeRejected(self::DETAILS[$column], $column);
    }
}
