<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegalEntityDepartment>
 */
class LegalEntityDepartmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory(),
            'department_id' => Department::factory(),
            'is_active' => true,
        ];
    }
}
