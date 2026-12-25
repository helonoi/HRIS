<?php

namespace Database\Factories;

use App\Modules\Organization\Models\JobGrade;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, supaya tidak terbaca sebagai golongan asli.
 *
 * @extends Factory<JobGrade>
 */
class JobGradeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('Golongan Fiktif ######'),
            'rank' => fake()->unique()->numberBetween(1, 1_000_000),
            'is_active' => true,
        ];
    }
}
