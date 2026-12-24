<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, supaya tidak terbaca sebagai departemen asli.
 *
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('Departemen Fiktif ######'),
            'is_active' => true,
        ];
    }
}
