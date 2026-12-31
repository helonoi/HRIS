<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * WNI yang NIK-nya sudah terdaftar. Status yang ditulis sendiri tidak dicocokkan dengan data karyawannya.
 *
 * @extends Factory<TaxIdentityRecord>
 */
class TaxIdentityRecordFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'effective_from' => '2027-01-01',
            'status' => TaxIdentityStatus::RegisteredNik,
            // Bukan tanggal tetap, karena database menolak yang sesudah hari pencatatannya.
            'checked_on' => today()->toDateString(),
            'recorder_id' => User::factory(),
        ];
    }

    public function voided(): static
    {
        return $this->state(['voided_at' => now()]);
    }
}
