<?php

namespace Database\Factories;

use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, bukan fake()->city(), supaya tidak terbaca sebagai cabang asli.
 *
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legal_entity_id' => LegalEntity::factory(),
            'name' => fake()->unique()->numerify('Cabang Fiktif ######'),
            'time_zone' => BranchTimeZone::Jakarta,
            'is_active' => true,
        ];
    }
}
