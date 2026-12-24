<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_number' => fake()->unique()->numerify('FIKTIF-######'),
            'name' => fake()->name(),
            'user_id' => null,
        ];
    }
}
