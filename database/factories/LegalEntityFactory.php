<?php

namespace Database\Factories;

use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, bukan fake()->company(), supaya tidak terbaca sebagai perusahaan asli.
 *
 * @extends Factory<LegalEntity>
 */
class LegalEntityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('Badan Hukum Fiktif ######'),
            'is_active' => true,
        ];
    }
}
