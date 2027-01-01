<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Contracts\Enums\ContractType;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * PKWT selama tahun 2027.
 *
 * @extends Factory<EmploymentContract>
 */
class EmploymentContractFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'legal_entity_id' => LegalEntity::factory(),
            'type' => ContractType::FixedTerm,
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'recorder_id' => User::factory(),
        ];
    }

    /** PKWTT, tanpa masa percobaan. */
    public function permanent(): static
    {
        return $this->state(['type' => ContractType::Permanent, 'ends_on' => null]);
    }

    /** @param  string  $day  Hari terakhir kontraknya berlaku. */
    public function ended(string $day): static
    {
        return $this->state(['ended_on' => $day]);
    }

    public function voided(): static
    {
        return $this->state(['voided_at' => now()]);
    }
}
