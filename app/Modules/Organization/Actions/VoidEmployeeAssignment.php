<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Services\AccountAccess;
use App\Modules\Organization\Services\AssignmentVoider;
use App\Modules\Organization\Services\ManagerChain;
use App\Modules\Organization\Services\TemporaryAssignments;

/**
 * Membatalkan penempatan yang seharusnya tidak ada, tanpa pengganti. Penempatan sebelumnya berlaku lagi sampai perubahan
 * berikutnya. Penugasan sementara dibatalkan bersama baris kembalinya. Siapa yang membatalkan tercatat di riwayat perubahan. Internal modul Organization.
 */
final readonly class VoidEmployeeAssignment
{
    public function __construct(private AssignmentVoider $voider, private AccountAccess $access) {}

    /**
     * @throws AssignmentRejected Barisnya sudah dibatalkan, penempatan pertama, atau sisanya menjadi tidak sah.
     * @throws MasterDataRejected Unit penempatan sebelumnya sudah nonaktif.
     */
    public function handle(EmployeeAssignment $wrong): void
    {
        $this->access->track($wrong->employee_id, function () use ($wrong): void {
            $voided = $this->voider->void($wrong);

            // Batal bergabung bisa menjadi baris pertama, tetapi bukan penempatan. Sesudahnya, penempatan pertamanya dicatat ulang.
            if ($voided->status !== AssignmentStatus::DidNotJoin && EmployeeAssignment::query()->where('employee_id', $voided->employee_id)->whereNull('voided_at')
                ->where('effective_from', '<', $voided->effective_from->format('Y-m-d'))->doesntExist()) {
                throw new AssignmentRejected('Penempatan pertama tidak bisa dibatalkan, hanya bisa dikoreksi.');
            }

            TemporaryAssignments::settle($voided);
            $this->voider->recheck($voided);
            ManagerChain::requireNoLoop($voided->employee_id);
            event(new AssignmentChanged($voided->employee_id, $voided->effective_from));
        });
    }
}
