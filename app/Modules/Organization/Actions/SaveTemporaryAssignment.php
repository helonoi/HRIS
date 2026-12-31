<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Mencatat karyawan yang menjabat sementara, beserta kembalinya ke penempatan semula sehari sesudah tanggal selesai.
 * Golongannya tetap mengikuti jabatan semula. Dibatalkan lewat VoidEmployeeAssignment. Internal modul Organization.
 */
final readonly class SaveTemporaryAssignment
{
    public function __construct(private SaveEmployeeAssignment $save) {}

    /**
     * @param  DateTimeInterface  $lastDay  Hari terakhir penugasan.
     * @param  int|null  $seenAssignmentId  Sama dengan SaveEmployeeAssignment.
     * @param  Employee|ManagerOption  $manager  Atasan selama penugasan. Yang tidak disentuh sama dengan atasan semula.
     * @return AssignmentSnapshot Penempatan selama penugasan.
     *
     * @throws AssignmentRejected Belum aktif, sedang bertugas sementara, atau ada perubahan lain sebelum ia kembali.
     * @throws MasterDataRejected Unit penugasannya nonaktif, atau cabangnya milik badan hukum lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau karyawan yang dipilih sebagai atasan tidak ada.
     */
    public function handle(
        Employee $employee,
        DateTimeInterface $effectiveFrom,
        DateTimeInterface $lastDay,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        User $recorder,
        ?int $seenAssignmentId,
        Employee|ManagerOption $manager = ManagerOption::Unchanged,
    ): AssignmentSnapshot {
        return $this->save->handle(
            $employee, $effectiveFrom, AssignmentStatus::Active, $legalEntity, $branch, $department, $position,
            AssignmentReason::query()->where('code', AssignmentReasonCode::TemporaryAssignment)->sole(), $recorder,
            $seenAssignmentId, confirmedThrough: $lastDay, manager: $manager, temporary: true,
        );
    }
}
