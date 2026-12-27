<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\PositionGrade;
use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Karyawan aktif tanpa atasan. Cabang, departemen, dan jabatannya dibuat di badan hukum yang sama. Cabang, departemen,
 * atau jabatan yang ditulis sendiri harus disertai `legal_entity_id` yang memakainya.
 *
 * @extends Factory<EmployeeAssignment>
 */
class EmployeeAssignmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'effective_from' => '2027-01-01',
            'status' => AssignmentStatus::Active,
            'legal_entity_id' => LegalEntity::factory(),
            'branch_id' => fn (array $isi) => Branch::factory()->create(['legal_entity_id' => $isi['legal_entity_id']])->id,
            'department_id' => fn (array $isi) => LegalEntityDepartment::factory()->create(['legal_entity_id' => $isi['legal_entity_id']])->department_id,
            'position_id' => fn (array $isi) => LegalEntityPosition::factory()
                ->create(['legal_entity_id' => $isi['legal_entity_id'], 'position_id' => $this->gradedPosition()])->position_id,
            'reason_id' => $this->reason(AssignmentReasonCode::InitialPlacement),
            'recorder_id' => User::factory(),
        ];
    }

    public function onboarding(): static
    {
        return $this->state(['status' => AssignmentStatus::Onboarding]);
    }

    public function exited(): static
    {
        return $this->withoutUnit(AssignmentStatus::Exited);
    }

    public function didNotJoin(): static
    {
        return $this->withoutUnit(AssignmentStatus::DidNotJoin);
    }

    /** Penugasan sementara, dengan jabatan asli yang berbeda. */
    public function temporary(): static
    {
        return $this->state([
            'reason_id' => $this->reason(AssignmentReasonCode::TemporaryAssignment),
            'original_position_id' => fn (): int => $this->gradedPosition(),
        ]);
    }

    public function voided(): static
    {
        return $this->state(['voided_at' => now()]);
    }

    private function withoutUnit(AssignmentStatus $status): static
    {
        return $this->state(['status' => $status, ...array_fill_keys(
            ['legal_entity_id', 'branch_id', 'department_id', 'position_id', 'reason_id', 'manager_id', 'original_position_id'], null)]);
    }

    /** Id jabatan baru yang sudah punya golongan, karena jabatan tanpa golongan ditolak saat commit. */
    private function gradedPosition(): int
    {
        return PositionGrade::factory()->create()->position_id;
    }

    /** @return Closure(): int Id alasan bawaan, yang sudah dibuat migrasi. */
    private function reason(AssignmentReasonCode $code): Closure
    {
        return fn (): int => AssignmentReason::query()->where('code', $code)->sole()->id;
    }
}
