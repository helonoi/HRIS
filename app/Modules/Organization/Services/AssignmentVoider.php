<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\PositionGrades;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use Illuminate\Support\Facades\DB;

/** Membatalkan baris penempatan yang salah, untuk koreksi dan pembatalan. Internal modul Organization. */
final readonly class AssignmentVoider
{
    public function __construct(private PositionGrades $positionGrades) {}

    /**
     * Dipanggil sebagai perintah pertama di dalam transaksi.
     *
     * @return EmployeeAssignment Barisnya yang dibaca ulang. $wrong bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws AssignmentRejected Baris ini sudah dibatalkan.
     */
    public function void(EmployeeAssignment $wrong): EmployeeAssignment
    {
        // Kunci yang sama dengan SaveEmployeeAssignment, jadi yang dibaca sesudahnya sudah memuat perubahan orang lain.
        DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');
        $current = EmployeeAssignment::query()->findOrFail($wrong->id);

        if ($current->voided_at !== null) {
            throw new AssignmentRejected('Penempatan ini sudah dikoreksi atau dibatalkan orang lain. Muat ulang halaman, lalu periksa lagi.');
        }

        $current->setAttribute('voided_at', now());
        $current->save();

        return $current;
    }

    /**
     * Dipanggil sesudah penggantinya, bila ada, tersimpan. Penempatan sebelumnya sekarang berlaku lebih lama, jadi unit
     * dan golongannya harus masih bisa dipakai, dan perubahan berikutnya harus masih masuk akal.
     *
     * @throws AssignmentRejected
     * @throws MasterDataRejected Unit penempatan sebelumnya sudah nonaktif.
     */
    public function recheck(EmployeeAssignment $voided): void
    {
        $rows = EmployeeAssignment::query()->where('employee_id', $voided->employee_id)->whereNull('voided_at')->orderBy('effective_from')->get();
        AssignmentRules::checkOrder($rows, AssignmentReason::query()->where('code', AssignmentReasonCode::InitialPlacement)->sole()->id);

        $extended = $rows->last(fn (EmployeeAssignment $row): bool => $row->effective_from <= $voided->effective_from);

        // Yang tidak bekerja tidak punya unit.
        if ($extended === null || $extended->position_id === null) {
            return;
        }

        MasterData::requireActiveUnit(
            LegalEntity::query()->findOrFail($extended->legal_entity_id),
            Branch::query()->findOrFail($extended->branch_id),
            Department::query()->findOrFail($extended->department_id),
            Position::query()->findOrFail($extended->position_id),
        );

        if ($this->positionGrades->gradeFor($extended->original_position_id ?? $extended->position_id, $voided->effective_from) === null) {
            throw new AssignmentRejected('Jabatan di penempatan sebelumnya belum punya golongan pada tanggal ini. Lengkapi golongannya lebih dulu.');
        }
    }
}
