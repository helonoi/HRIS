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

    /**
     * Diisi lewat model, bukan di definition(), supaya raw() tidak memuat nomor polos yang ditolak CHECK.
     * Nomor yang ditulis di create() atau make() tidak ditimpa, juga bila null.
     */
    public function configure(): static
    {
        return $this->afterMaking(fn (Employee $employee) => $employee->forceFill(array_diff_key([
            // Kode wilayah 99 tidak ada, jadi nomornya tidak bisa milik orang sungguhan.
            'nik' => fake()->unique()->numerify('99##############'),
            'bpjs_health_number' => fake()->unique()->numerify('99999########'),
            'bpjs_employment_number' => fake()->unique()->numerify('FIKTIF#####'),
        ], $employee->getAttributes())));
    }
}
