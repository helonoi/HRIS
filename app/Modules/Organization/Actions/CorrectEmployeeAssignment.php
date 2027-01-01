<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\ManagerOption;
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
use App\Modules\Organization\Services\AccountAccess;
use App\Modules\Organization\Services\AssignmentVoider;
use App\Modules\Organization\Services\TemporaryAssignments;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Memperbaiki salah input penempatan: membatalkan baris yang salah, lalu menambah penggantinya. Penggantinya membawa
 * alasan aslinya, juga bila alasan itu sudah nonaktif, dan menunjuk baris yang salah. Internal modul Organization.
 */
final readonly class CorrectEmployeeAssignment
{
    public function __construct(private AssignmentVoider $voider, private SaveEmployeeAssignment $save, private AccountAccess $access) {}

    /**
     * Parameter lainnya sama dengan SaveEmployeeAssignment.
     *
     * @param  Employee|ManagerOption  $manager  Yang tidak disentuh disalin dari baris yang salah.
     *
     * @throws AssignmentRangeUnconfirmed Rentang tanggalnya berbeda dari yang dikonfirmasi. Tidak ada yang tersimpan.
     * @throws AssignmentRejected Barisnya sudah dibatalkan, tidak ada yang dikoreksi, atau penggantinya tidak sah.
     * @throws MasterDataRejected Unit pengganti, atau unit yang berlaku lagi karena tanggalnya pindah, sudah nonaktif.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau karyawan yang dipilih sebagai atasan tidak ada.
     */
    public function handle(
        EmployeeAssignment $wrong,
        DateTimeInterface $effectiveFrom,
        AssignmentStatus $status,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        User $recorder,
        ?DateTimeInterface $confirmedThrough,
        Employee|ManagerOption $manager = ManagerOption::Unchanged,
    ): AssignmentSnapshot {
        return $this->access->track($wrong->employee_id, function () use ($wrong, $effectiveFrom, $status, $legalEntity, $branch, $department, $position, $recorder, $confirmedThrough, $manager): AssignmentSnapshot {
            $voided = $this->voider->void($wrong);

            if ($voided->reason_id === null) {
                throw new AssignmentRejected('Keluar dan batal bergabung tidak bisa dikoreksi di sini. Batalkan, lalu catat ulang lewat prosesnya sendiri.');
            }

            if ($voided->isTemporary()) {
                throw new AssignmentRejected('Penugasan sementara tidak bisa dikoreksi di sini. Ubah tanggal selesainya, atau batalkan lalu catat ulang.');
            }

            TemporaryAssignments::settle($voided);
            $snapshot = $this->save->handle(
                Employee::query()->findOrFail($voided->employee_id), $effectiveFrom, $status, $legalEntity, $branch, $department, $position,
                AssignmentReason::query()->findOrFail($voided->reason_id), $recorder, seenAssignmentId: null, confirmedThrough: $confirmedThrough, manager: $manager, corrected: $voided,
            );
            $this->voider->recheck($voided);

            return $snapshot;
        });
    }
}
