<?php

namespace Database\Factories;

use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegalEntityPosition>
 */
class LegalEntityPositionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory(),
            'position_id' => Position::factory(),
            'is_active' => true,
        ];
    }
}
