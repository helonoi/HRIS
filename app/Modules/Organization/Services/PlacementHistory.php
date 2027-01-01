<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Riwayat penempatan seorang karyawan untuk ditampilkan. Tidak memeriksa hak akses. Internal modul Organization. */
final readonly class PlacementHistory
{
    /**
     * Penempatan yang tidak dibatalkan, dari yang terbaru, termasuk yang belum mulai. `is_current` paling banyak satu, dan
     * tidak ada bila semuanya belum mulai. Tanggalnya berbentuk YYYY-MM-DD, dan `through` kosong bila belum ada berikutnya.
     *
     * @return list<array{from: string, through: ?string, is_current: bool, status: AssignmentStatus, position: ?string, department: ?string, branch: ?string, legal_entity: ?string, manager: ?string, reason: ?string}>
     */
    public function of(Employee $employee): array
    {
        $today = EffectiveDate::day(EffectiveDate::today());
        $rows = DB::table('employee_assignments as own')
            ->leftJoin('legal_entities', 'legal_entities.id', 'own.legal_entity_id')
            ->leftJoin('branches', 'branches.id', 'own.branch_id')
            ->leftJoin('departments', 'departments.id', 'own.department_id')
            ->leftJoin('positions', 'positions.id', 'own.position_id')
            ->leftJoin('employees as managers', 'managers.id', 'own.manager_id')
            ->leftJoin('assignment_reasons', 'assignment_reasons.id', 'own.reason_id')
            ->where('own.employee_id', $employee->id)->whereNull('own.voided_at')
            ->orderByDesc('own.effective_from')
            ->select([
                'own.effective_from', 'own.status', 'positions.name as position', 'departments.name as department', 'branches.name as branch',
                'legal_entities.name as legal_entity', 'managers.name as manager', 'assignment_reasons.name as reason',
            ])
            // Perubahan berikutnya mengakhiri penempatan ini, apa pun statusnya.
            ->selectRaw('lead(own.effective_from) over (order by own.effective_from) - 1 as through')
            ->get();

        return array_values($rows->map(fn (stdClass $row): array => [
            'from' => $row->effective_from,
            'through' => $row->through,
            'is_current' => $row->effective_from <= $today && ($row->through === null || $row->through >= $today),
            'status' => AssignmentStatus::from($row->status),
            'position' => $row->position,
            'department' => $row->department,
            'branch' => $row->branch,
            'legal_entity' => $row->legal_entity,
            'manager' => $row->manager,
            'reason' => $row->reason,
        ])->all());
    }
}
