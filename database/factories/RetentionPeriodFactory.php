<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Core\Models\RetentionPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Jenis data, lama, dan dokumennya sengaja jelas fiktif, supaya tidak terbaca sebagai kebijakan asli.
 *
 * @extends Factory<RetentionPeriod>
 */
class RetentionPeriodFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'data_type' => 'uji.fiktif',
            'months' => 1,
            'effective_from' => '2027-01-01',
            'policy_reference' => fake()->numerify('Dokumen Fiktif ######'),
            'recorder_id' => User::factory(),
        ];
    }
}
