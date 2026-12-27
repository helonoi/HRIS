<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Contracts\PositionGrades;
use App\Modules\Organization\Exceptions\AssignmentRangeUnconfirmed;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\AssignmentRules;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\MasterData;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Mencatat penempatan karyawan mulai tanggal tertentu, sampai perubahan berikutnya. Tanggalnya boleh sudah lewat atau
 * belum tiba. Atasannya disalin dari baris yang digantikan. Alasan di perubahan berikutnya tidak diperiksa ulang.
 * Internal modul Organization.
 */
final readonly class SaveEmployeeAssignment
{
    private const array UNIT = ['legal_entity_id', 'branch_id', 'department_id', 'position_id', 'original_position_id'];

    public function __construct(private EmployeeAssignments $assignments, private PositionGrades $positionGrades) {}

    /**
     * @param  int|null  $seenAssignmentId  Id baris yang berlaku pada $effectiveFrom saat pengguna membuka halaman. Null
     *                                      bila karyawannya belum punya penempatan.
     * @param  DateTimeInterface|null  $confirmedThrough  Hari terakhir berlaku yang sudah dikonfirmasi pengguna. Null
     *                                                    berarti tanpa batas akhir.
     * @return AssignmentSnapshot Penempatan yang baru disimpan, beserta rentang tanggalnya.
     *
     * @throws AssignmentRangeUnconfirmed Rentang tanggalnya berbeda dari yang dikonfirmasi. Tidak ada yang tersimpan.
     * @throws AssignmentRejected Datanya sudah usang, tidak ada yang berubah, atau tanggal, status, atau alasannya tidak sah.
     * @throws MasterDataRejected Unit atau penandanya nonaktif, atau cabangnya milik badan hukum lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(
        Employee $employee,
        DateTimeInterface $effectiveFrom,
        AssignmentStatus $status,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        AssignmentReason $reason,
        User $recorder,
        ?int $seenAssignmentId,
        ?DateTimeInterface $confirmedThrough,
    ): AssignmentSnapshot {
        $day = EffectiveDate::day($effectiveFrom);
        $confirmedDay = $confirmedThrough === null ? null : EffectiveDate::day($confirmedThrough);

        try {
            return DB::transaction(function () use ($employee, $effectiveFrom, $day, $status, $legalEntity, $branch, $department, $position, $reason, $recorder, $seenAssignmentId, $confirmedDay): AssignmentSnapshot {
                // Harus perintah pertama, supaya semua yang dibaca sesudahnya sudah memuat perubahan orang sebelumnya.
                // Seluruh tabelnya, bukan satu karyawan, karena lingkaran atasan melibatkan banyak orang. Pembaca tidak menunggu.
                DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');

                $rows = EmployeeAssignment::query()->where('employee_id', $employee->id)->whereNull('voided_at');
                $replaced = $rows->clone()->where('effective_from', '<=', $day)->orderByDesc('effective_from')->first();
                $next = $rows->clone()->where('effective_from', '>', $day)->orderBy('effective_from')->first();
                self::checkReplaced($replaced, $next, $seenAssignmentId);

                // Alasannya dibaca ulang dan dikunci, supaya tidak dinonaktifkan orang lain sebelum tersimpan.
                $currentReason = AssignmentReason::query()->sharedLock()->find($reason->id);

                if ($currentReason?->is_active !== true) {
                    throw new AssignmentRejected('Alasan ini nonaktif atau sudah dihapus. Pilih alasan lain.');
                }

                AssignmentRules::checkStatus($status, $currentReason->code, $replaced, $next);
                MasterData::requireActiveUnit($legalEntity, $branch, $department, $position);

                $change = (new EmployeeAssignment)->forceFill([
                    'employee_id' => $employee->id, 'effective_from' => $day, 'status' => $status,
                    'legal_entity_id' => $legalEntity->id, 'branch_id' => $branch->id, 'department_id' => $department->id, 'position_id' => $position->id,
                    'manager_id' => $replaced?->manager_id, 'reason_id' => $currentReason->id, 'recorder_id' => $recorder->id,
                ]);

                if ($replaced?->status === $status && $change->only(self::UNIT) === $replaced->only(self::UNIT)) {
                    throw new AssignmentRejected('Tidak ada yang berubah dari penempatan sebelumnya.');
                }

                // Selama penugasan sementara, golongannya mengikuti jabatan asli.
                $oldPositionId = $replaced->original_position_id ?? $replaced->position_id ?? $position->id;
                $grades = $this->positionGrades->gradesFor([$position->id, $oldPositionId], $effectiveFrom);

                if ($grades[$position->id] === null) {
                    throw new AssignmentRejected('Jabatan ini belum punya golongan pada tanggal ini. Pilih tanggal lain, atau lengkapi golongan jabatannya.');
                }

                AssignmentRules::checkReason($currentReason->code, $replaced?->legal_entity_id !== $legalEntity->id, $grades[$oldPositionId], $grades[$position->id]);

                $through = $next?->effective_from->subDay();

                if ($through?->format('Y-m-d') !== $confirmedDay) {
                    throw new AssignmentRangeUnconfirmed($change->effective_from, $through);
                }

                $change->save();

                return $this->assignments->on($employee->id, $effectiveFrom) ?? throw new LogicException('Penempatan yang baru disimpan tidak terbaca.');
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $exception->index === 'employee_assignments_employee_id_effective_from_unique'
                ? new AssignmentRejected('Penempatan karyawan ini sudah diubah pada tanggal yang sama. Koreksi perubahan yang sudah ada.')
                : $exception;
        }
    }

    /** @throws AssignmentRejected */
    private static function checkReplaced(?EmployeeAssignment $replaced, ?EmployeeAssignment $next, ?int $seenAssignmentId): void
    {
        $message = match (true) {
            $replaced === null && $next !== null => 'Tanggal ini sebelum penempatan pertama karyawan ini, yang mulai '
                .$next->effective_from->translatedFormat('j F Y').'. Koreksi penempatan pertama itu.',
            in_array($replaced?->status, [AssignmentStatus::Exited, AssignmentStatus::DidNotJoin], true) => 'Karyawan ini sudah keluar atau batal bergabung pada tanggal ini.',
            $replaced?->id !== $seenAssignmentId => 'Penempatan karyawan ini sudah berubah sejak halaman dibuka. Muat ulang halaman, lalu periksa lagi.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }
    }
}
