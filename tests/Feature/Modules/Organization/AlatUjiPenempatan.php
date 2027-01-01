<?php

namespace Tests\Feature\Modules\Organization;

use App\Models\User;
use App\Modules\Organization\Actions\CorrectEmployeeAssignment;
use App\Modules\Organization\Actions\SaveEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Alat bantu bersama untuk tes penyimpanan penempatan. Tanggal contohnya tahun 2026. */
final class AlatUjiPenempatan
{
    /** Jabatan yang dipakai badan hukum itu. $urutan adalah tinggi golongannya, dan yang sama memakai golongan yang sama. */
    public static function jabatan(LegalEntity $badan, ?int $urutan = null, string $sejak = '2026-01-01'): Position
    {
        $golongan = ($urutan === null ? null : JobGrade::query()->firstWhere('rank', $urutan))
            ?? JobGrade::factory()->create($urutan === null ? [] : ['rank' => $urutan]);
        $jabatan = PositionGrade::factory()->for($golongan)->create(['effective_from' => $sejak])->position;
        LegalEntityPosition::factory()->for($badan)->for($jabatan)->create();

        return $jabatan;
    }

    /** @return array{legalEntity: LegalEntity, branch: Branch, department: mixed, position: Position} */
    public static function unit(?LegalEntity $badan = null, ?int $urutan = null): array
    {
        $badan ??= LegalEntity::factory()->create();

        return [
            'legalEntity' => $badan,
            'branch' => Branch::factory()->for($badan)->create(),
            'department' => LegalEntityDepartment::factory()->for($badan)->create()->department,
            'position' => self::jabatan($badan, $urutan),
        ];
    }

    public static function alasan(AssignmentReasonCode $kode): AssignmentReason
    {
        return AssignmentReason::query()->where('code', $kode)->sole();
    }

    /**
     * Menulis penempatan langsung lewat factory, tanpa pemeriksaan Action.
     *
     * @param  array{legalEntity: LegalEntity, branch: Branch, department: mixed, position: Position}  $unit
     * @param  array<string, mixed>  $isi
     */
    public static function tulis(Employee $orang, string $tanggal, array $unit, array $isi = []): EmployeeAssignment
    {
        return EmployeeAssignment::factory()->create([
            'employee_id' => $orang, 'effective_from' => $tanggal, 'legal_entity_id' => $unit['legalEntity'],
            'branch_id' => $unit['branch'], 'department_id' => $unit['department'], 'position_id' => $unit['position'], ...$isi,
        ]);
    }

    /**
     * Isian Action. Yang tidak ditulis di $isi: status aktif, reorganisasi, pencatat baru, id baris yang memang berlaku
     * pada tanggal itu, dan rentang tanpa batas akhir.
     *
     * @param  array<string, mixed>  $isi  Nama parameternya sama dengan milik Action. Unitnya wajib ada.
     * @return array<string, mixed>
     */
    public static function isian(Employee $orang, string $tanggal, array $isi): array
    {
        return [
            'employee' => $orang,
            'effectiveFrom' => new DateTimeImmutable($tanggal),
            'status' => AssignmentStatus::Active,
            'reason' => self::alasan(AssignmentReasonCode::Reorganization),
            // Tanpa event, supaya akunnya sendiri tidak ikut tercatat di `audits` yang dihitung tes.
            'recorder' => User::factory()->createQuietly(),
            'seenAssignmentId' => self::berlaku($orang)->where('effective_from', '<=', $tanggal)->get()->last()?->id,
            'confirmedThrough' => null,
            ...$isi,
        ];
    }

    /** @param  array<string, mixed>  $isi  Sama dengan isian(). */
    public static function simpan(Employee $orang, string $tanggal, array $isi): AssignmentSnapshot
    {
        return app(SaveEmployeeAssignment::class)->handle(...self::isian($orang, $tanggal, $isi));
    }

    /**
     * Mengganti atasannya saja, dengan alasan ganti atasan. Status dan unitnya sama dengan yang berlaku pada tanggal itu.
     *
     * @param  array<string, mixed>  $isi  Sama dengan isian().
     */
    public static function gantiAtasan(Employee $orang, Employee|ManagerOption $atasan, string $tanggal, array $isi = []): AssignmentSnapshot
    {
        $baris = self::berlaku($orang)->where('effective_from', '<=', $tanggal)->get()->last();

        return self::simpan($orang, $tanggal, [
            ...self::isiBaris($baris),
            'reason' => self::alasan(AssignmentReasonCode::ManagerChange),
            'manager' => $atasan,
            ...$isi,
        ]);
    }

    /**
     * Mengoreksi baris itu. Yang tidak ditulis di $isi sama dengan baris yang salah, tanpa batas akhir. Baris tanpa unit,
     * misalnya keluar, butuh status dan unit di $isi.
     *
     * @param  array<string, mixed>  $isi  Nama parameternya sama dengan milik CorrectEmployeeAssignment.
     */
    public static function koreksi(EmployeeAssignment $salah, array $isi = [], ?string $tanggal = null): AssignmentSnapshot
    {
        return app(CorrectEmployeeAssignment::class)->handle(...[
            'wrong' => $salah, 'effectiveFrom' => $tanggal === null ? $salah->effective_from : new DateTimeImmutable($tanggal),
            ...($salah->legal_entity_id === null ? [] : self::isiBaris($salah)), 'recorder' => User::factory()->createQuietly(), 'confirmedThrough' => null, ...$isi,
        ]);
    }

    /** @return array<string, mixed> Status dan unit baris itu, dengan nama parameter milik Action. */
    private static function isiBaris(EmployeeAssignment $baris): array
    {
        return [
            'status' => $baris->status,
            'legalEntity' => LegalEntity::query()->findOrFail($baris->legal_entity_id),
            'branch' => Branch::query()->findOrFail($baris->branch_id),
            'department' => Department::query()->findOrFail($baris->department_id),
            'position' => Position::query()->findOrFail($baris->position_id),
        ];
    }

    /** @return Builder<EmployeeAssignment> Baris yang tidak dibatalkan, dari tanggal terlama. */
    public static function berlaku(Employee $orang): Builder
    {
        return EmployeeAssignment::query()->where('employee_id', $orang->id)->whereNull('voided_at')->orderBy('effective_from');
    }

    /** @return list<string> Riwayat yang berlaku, misalnya `2026-01-01 active`. */
    public static function riwayat(Employee $orang): array
    {
        return self::berlaku($orang)->get()->map(fn (EmployeeAssignment $baris): string => $baris->effective_from->format('Y-m-d').' '.$baris->status->value)->all();
    }

    /**
     * Pembanding untuk pemeriksa lingkaran: atasan setiap orang dihitung hari demi hari, lalu ditelusuri satu per satu.
     *
     * @param  list<string>  $hari  Dari yang paling awal, tanpa hari yang terlewat, sampai perubahan terakhir.
     * @return string|null Hari pertama rantai atasan $orang kembali ke dirinya sendiri.
     */
    public static function hariMelingkar(int $orang, array $hari): ?string
    {
        $baris = DB::table('employee_assignments')->whereNull('voided_at')->orderBy('effective_from')->get(['employee_id', 'manager_id', 'effective_from']);

        foreach ($hari as $satu) {
            // Baris yang lebih baru menimpa yang lama. Atasan orang yang keluar kosong.
            $atasan = $baris->where('effective_from', '<=', $satu)->pluck('manager_id', 'employee_id')->all();
            $dilewati = [];

            for ($kini = $atasan[$orang] ?? null; $kini !== null && ! isset($dilewati[$kini]); $kini = $atasan[$kini] ?? null) {
                $dilewati[$kini] = true;
            }

            if (isset($dilewati[$orang])) {
                return $satu;
            }
        }

        return null;
    }
}
