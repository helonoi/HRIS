<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Mendaftarkan karyawan baru yang mulai onboarding. Identitas dan penempatan pertamanya tersimpan bersama, atau tidak sama
 * sekali. Akun login dihubungkan belakangan lewat SaveEmployee. Internal modul Organization.
 */
final readonly class RegisterEmployee
{
    public function __construct(private SaveEmployee $saveEmployee, private SaveEmployeeAssignment $saveAssignment) {}

    /**
     * @param  array{nik?: ?string, bpjs_health_number?: ?string, bpjs_employment_number?: ?string, passport_number?: ?string, residence_permit_number?: ?string, npwp_number?: ?string, nationality?: ?string, residence_permit_expires_on?: ?string}  $numbers  Yang wajib mengikuti kewarganegaraannya. Nomor BPJS boleh menyusul.
     * @param  Employee|ManagerOption  $manager  Wajib ditulis, supaya atasan tidak kosong karena lupa.
     * @return int Hanya id karyawan, supaya nomor identitasnya tidak ikut terbawa.
     *
     * @throws NameRejected Nomor induk atau nama ditolak NameCleaner.
     * @throws EmployeeRejected Data identitasnya salah format, belum lengkap, atau sudah dipakai, termasuk oleh orang yang seharusnya dicatat masuk lagi.
     * @throws AssignmentRejected Golongan jabatan atau atasannya tidak sah pada tanggal itu.
     * @throws MasterDataRejected Unit atau penandanya nonaktif, atau cabangnya milik badan hukum lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau karyawan yang dipilih sebagai atasan tidak ada.
     */
    public function handle(
        #[SensitiveParameter] string $employeeNumber,
        #[SensitiveParameter] string $name,
        #[SensitiveParameter] array $numbers,
        DateTimeInterface $effectiveFrom,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        User $recorder,
        Employee|ManagerOption $manager,
    ): int {
        return DB::transaction(function () use ($employeeNumber, $name, $numbers, $effectiveFrom, $legalEntity, $branch, $department, $position, $recorder, $manager): int {
            // Kunci yang sama dengan SaveEmployeeAssignment, diambil sebelum menulis karyawannya. Kalau sesudahnya, dua
            // pemanggil yang mendaftarkan beberapa orang dalam satu transaksi bisa saling menunggu.
            DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');
            self::requireNotFormer($numbers['nik'] ?? null);

            $employee = $this->saveEmployee->handle($employeeNumber, $name, user: null, numbers: $numbers);
            $this->saveAssignment->handle(
                $employee, $effectiveFrom, AssignmentStatus::Onboarding, $legalEntity, $branch, $department, $position,
                AssignmentReason::query()->where('code', AssignmentReasonCode::InitialPlacement)->sole(), $recorder,
                seenAssignmentId: null, confirmedThrough: null, manager: $manager,
            );

            return $employee->id;
        });
    }

    /**
     * Memeriksa identitasnya sebelum penempatannya diisi, dengan aturan dan pesan yang sama seperti handle(), karena
     * karyawannya memang disimpan lalu dibatalkan. Nomornya masih bisa dipakai orang lain sebelum handle() dijalankan.
     *
     * @param  array{nik?: ?string, bpjs_health_number?: ?string, bpjs_employment_number?: ?string, passport_number?: ?string, residence_permit_number?: ?string, npwp_number?: ?string, nationality?: ?string, residence_permit_expires_on?: ?string}  $numbers
     *
     * @throws NameRejected
     * @throws EmployeeRejected
     */
    public function checkIdentity(#[SensitiveParameter] string $employeeNumber, #[SensitiveParameter] string $name, #[SensitiveParameter] array $numbers): void
    {
        DB::beginTransaction();

        try {
            self::requireNotFormer($numbers['nik'] ?? null);
            $this->saveEmployee->handle($employeeNumber, $name, user: null, numbers: $numbers);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Diperiksa sebelum menyimpan, karena nomor induk lama yang ikut diketik lagi akan ditolak lebih dulu sebagai nomor
     * ganda. NIK ganda lainnya, juga yang salah format, ditolak SaveEmployee.
     *
     * @throws EmployeeRejected
     */
    private static function requireNotFormer(#[SensitiveParameter] mixed $nik): void
    {
        $ownerId = Employee::query()->whereEncrypted('nik', $nik)->value('id');
        // Yang terakhir tercatat, apa pun tanggalnya: yang keluarnya belum tiba pun kembalinya lewat proses masuk lagi.
        $last = $ownerId === null ? null : EmployeeAssignment::query()->where('employee_id', $ownerId)->whereNull('voided_at')->orderByDesc('effective_from')->first();

        if ($last?->status->isWorking() === false) {
            throw new EmployeeRejected('NIK ini milik orang yang sudah tercatat keluar atau batal bergabung. Catat lewat proses masuk lagi, bukan sebagai karyawan baru.', 'nik');
        }
    }
}
