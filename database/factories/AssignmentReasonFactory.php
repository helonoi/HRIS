<?php

namespace Database\Factories;

use App\Modules\Organization\Models\AssignmentReason;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Alasan tanpa kode, seperti yang ditambah HR. Alasan bawaan sudah dibuat migrasi.
 *
 * @extends Factory<AssignmentReason>
 */
class AssignmentReasonFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('Alasan Fiktif ######'),
            'is_active' => true,
        ];
    }
}
