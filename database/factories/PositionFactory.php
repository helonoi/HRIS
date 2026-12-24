<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, supaya tidak terbaca sebagai jabatan asli.
 *
 * @extends Factory<Position>
 */
class PositionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('Jabatan Fiktif ######'),
            'is_active' => true,
        ];
    }
}
