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
 * Mencatat karyawan yang masuk lagi sesudah keluar atau batal bergabung, dengan baris karyawan dan nomor induk yang sama.
 * Mulainya onboarding, seperti penempatan pertama, lalu menjadi aktif lewat SaveEmployeeAssignment. Internal modul Organization.
 */
final readonly class RejoinEmployee
{
    public function __construct(private SaveEmployeeAssignment $save) {}

    /**
     * @param  Employee|ManagerOption  $manager  Wajib ditulis, karena atasan di masa kerja sebelumnya tidak disalin.
     *
     * @throws AssignmentRejected Belum keluar atau sudah tercatat masuk lagi, atau golongan atau atasannya tidak sah.
     * @throws MasterDataRejected Unit atau penandanya nonaktif, atau cabangnya milik badan hukum lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau karyawan yang dipilih sebagai atasan tidak ada.
     */
    public function handle(
        Employee $employee,
        DateTimeInterface $effectiveFrom,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        User $recorder,
        Employee|ManagerOption $manager,
    ): AssignmentSnapshot {
        return $this->save->handle(
            $employee, $effectiveFrom, AssignmentStatus::Onboarding, $legalEntity, $branch, $department, $position,
            AssignmentReason::query()->where('code', AssignmentReasonCode::InitialPlacement)->sole(), $recorder,
            seenAssignmentId: null, confirmedThrough: null, manager: $manager, rejoining: true,
        );
    }
}
