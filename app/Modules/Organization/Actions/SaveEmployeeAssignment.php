<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\MasterData;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Mencatat penempatan karyawan mulai tanggal tertentu, sampai perubahan berikutnya. Tanggalnya boleh sudah lewat atau
 * belum tiba. Atasannya disalin dari baris yang digantikan. Internal modul Organization.
 */
final readonly class SaveEmployeeAssignment
{
    public function __construct(private EmployeeAssignments $assignments) {}

    /**
     * @param  int|null  $seenAssignmentId  Id baris yang berlaku pada $effectiveFrom saat pengguna membuka halaman. Null
     *                                      bila karyawannya belum punya penempatan.
     * @return AssignmentSnapshot Penempatan yang baru disimpan, beserta rentang tanggalnya.
     *
     * @throws AssignmentRejected Datanya sudah usang, atau tanggalnya sebelum penempatan pertama.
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
    ): AssignmentSnapshot {
        $day = EffectiveDate::day($effectiveFrom);

        return DB::transaction(function () use ($employee, $effectiveFrom, $day, $status, $legalEntity, $branch, $department, $position, $reason, $recorder, $seenAssignmentId): AssignmentSnapshot {
            // Harus perintah pertama, supaya semua yang dibaca sesudahnya sudah memuat perubahan orang sebelumnya.
            // Seluruh tabelnya, bukan satu karyawan, karena lingkaran atasan melibatkan banyak orang. Pembaca tidak menunggu.
            DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');

            $rows = EmployeeAssignment::query()->where('employee_id', $employee->id)->whereNull('voided_at');
            $replaced = $rows->clone()->where('effective_from', '<=', $day)->orderByDesc('effective_from')->first();
            $next = $rows->clone()->where('effective_from', '>', $day)->orderBy('effective_from')->first();
            self::checkReplaced($replaced, $next, $seenAssignmentId);

            MasterData::requireActiveUnit($legalEntity, $branch, $department, $position);

            $change = (new EmployeeAssignment)->forceFill([
                'employee_id' => $employee->id, 'effective_from' => $day, 'status' => $status,
                'legal_entity_id' => $legalEntity->id, 'branch_id' => $branch->id, 'department_id' => $department->id, 'position_id' => $position->id,
                'manager_id' => $replaced?->manager_id, 'reason_id' => $reason->id, 'recorder_id' => $recorder->id,
            ]);

            $change->save();

            return $this->assignments->on($employee->id, $effectiveFrom) ?? throw new LogicException('Penempatan yang baru disimpan tidak terbaca.');
        });
    }

    /** @throws AssignmentRejected */
    private static function checkReplaced(?EmployeeAssignment $replaced, ?EmployeeAssignment $next, ?int $seenAssignmentId): void
    {
        $message = match (true) {
            $replaced === null && $next !== null => 'Tanggal ini sebelum penempatan pertama karyawan ini, yang mulai '
                .$next->effective_from->translatedFormat('j F Y').'. Koreksi penempatan pertama itu.',
            $replaced?->id !== $seenAssignmentId => 'Penempatan karyawan ini sudah berubah sejak halaman dibuka. Muat ulang halaman, lalu periksa lagi.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }
    }
}
