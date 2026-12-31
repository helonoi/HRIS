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
            'nationality' => 'ID',
        ];
    }

    public function foreigner(): static
    {
        return $this->state(['nationality' => 'JP']);
    }

    /**
     * Awalan 999999999 tidak lolos digit pemeriksa NPWP, jadi nomornya kecil kemungkinan milik orang sungguhan.
     * Seperti di configure(), nomor yang ditulis di create() atau make() tidak ditimpa.
     *
     * @param  15|16  $digits
     */
    public function withNpwp(int $digits = 16): static
    {
        return $this->afterMaking(fn (Employee $employee) => $employee->forceFill(array_diff_key([
            'npwp_number' => ($digits === 16 ? '0' : '').fake()->unique()->numerify('999999999######'),
        ], $employee->getAttributes())));
    }

    /**
     * Diisi lewat model, bukan di definition(), supaya raw() tidak memuat nomor polos yang ditolak CHECK.
     * Nomor yang ditulis di create() atau make() tidak ditimpa, juga bila null. Yang wajib mengikuti kewarganegaraannya.
     */
    public function configure(): static
    {
        return $this->afterMaking(fn (Employee $employee) => $employee->forceFill(array_diff_key([
            ...($employee->nationality === 'ID' ? [
                // Kode wilayah 99 tidak ada, jadi nomornya tidak bisa milik orang sungguhan.
                'nik' => fake()->unique()->numerify('99##############'),
            ] : [
                'passport_number' => fake()->unique()->numerify('FIKTIF######'),
                'residence_permit_number' => fake()->unique()->numerify('FIKTIFIZIN######'),
                'residence_permit_expires_on' => today()->addYear()->toDateString(),
            ]),
            'bpjs_health_number' => fake()->unique()->numerify('99999########'),
            'bpjs_employment_number' => fake()->unique()->numerify('FIKTIF#####'),
        ], $employee->getAttributes())));
    }
}
