<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Contracts\EmployeeIdentities;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Exceptions\TaxIdentityRejected;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use App\Modules\Payroll\Services\CalendarDay;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Mencatat status identitas pajak karyawan mulai tanggal tertentu, sampai catatan berikutnya. Pemeriksaan ulang yang
 * hasilnya sama juga dicatat sebagai baris baru. Internal modul Payroll.
 *
 * Statusnya dicocokkan dengan NIK dan NPWP sekarang, kecuali sampai hari ini sudah digantikan catatan lain. Status lama
 * yang baru dicatat belakangan tidak bisa dicocokkan, karena NIK dan NPWP tidak menyimpan riwayat.
 */
final readonly class RecordTaxIdentity
{
    public function __construct(private EmployeeIdentities $identities) {}

    /**
     * @param  DateTimeInterface  $effectiveFrom  Boleh sudah lewat atau belum tiba, dan tidak dibandingkan dengan $checkedOn.
     * @param  DateTimeInterface  $checkedOn  Hari HR melihat buktinya.
     * @param  DateTimeInterface  $today  Menentukan apakah status ini sudah digantikan catatan lain. Tidak dipakai untuk memeriksa $checkedOn.
     *
     * @throws TaxIdentityRejected Statusnya "belum diperiksa" atau tidak cocok dengan data karyawannya, tanggal periksanya di masa depan, atau tanggal berlakunya sudah dipakai catatan lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(Employee $employee, TaxIdentityStatus $status, DateTimeInterface $effectiveFrom, DateTimeInterface $checkedOn, User $recorder, DateTimeInterface $today): TaxIdentityRecord
    {
        [$effectiveDay, $checkedDay, $todayDay] = [CalendarDay::of($effectiveFrom), CalendarDay::of($checkedOn), CalendarDay::of($today)];

        if ($status === TaxIdentityStatus::Unchecked) {
            throw new TaxIdentityRejected('"Belum diperiksa" bukan hasil pemeriksaan. Pilih status lain.');
        }

        // Hari ini di WIT, yang paling awal berganti hari. Di UTC, tanggal yang benar masih ditolak setiap pagi di Indonesia.
        if ($checkedDay > now(BranchTimeZone::Jayapura->value)->toDateString()) {
            throw new TaxIdentityRejected('Tanggal periksa tidak boleh di masa depan.');
        }

        try {
            return DB::transaction(function () use ($employee, $status, $effectiveDay, $checkedDay, $recorder, $todayDay): TaxIdentityRecord {
                // Harus perintah pertama, supaya NIK atau NPWP tidak dikosongkan antara pemeriksaan dan penyimpanan.
                // Hanya id-nya yang diambil, karena Payroll tidak membaca nomornya.
                $employeeId = Employee::query()->lock('for no key update')->findOrFail($employee->id, ['id'])->id;
                $missing = $status->missingNumber($this->identities->presenceOf([$employeeId])[$employeeId]);

                if ($missing !== null && ! $this->isReplaced($employeeId, $effectiveDay, $todayDay)) {
                    throw new TaxIdentityRejected("Status ini tidak cocok, karena {$missing} karyawan ini kosong. Lengkapi {$missing}-nya, atau pilih status lain.");
                }

                $record = (new TaxIdentityRecord)->forceFill([
                    'employee_id' => $employeeId, 'effective_from' => $effectiveDay, 'status' => $status,
                    'checked_on' => $checkedDay, 'recorder_id' => $recorder->id,
                ]);
                $record->save();

                return $record;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $exception->index === 'tax_identity_records_employee_id_effective_from_unique'
                ? new TaxIdentityRejected('Status identitas pajak karyawan ini sudah dicatat untuk tanggal berlaku yang sama. Koreksi catatan yang sudah ada.')
                : $exception;
        }
    }

    /** Apakah ada catatan lain yang mulai berlaku sesudah status ini, paling lambat hari ini. */
    private function isReplaced(int $employeeId, string $effectiveDay, string $todayDay): bool
    {
        return TaxIdentityRecord::query()->where('employee_id', $employeeId)->whereNull('voided_at')
            ->where('effective_from', '>', $effectiveDay)->where('effective_from', '<=', $todayDay)->exists();
    }
}
