<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Namanya sengaja jelas fiktif, supaya tidak terbaca sebagai jabatan asli.
 *
 * Jabatannya belum punya golongan. Database baru menolaknya saat commit, jadi tidak terasa di dalam transaksi
 * tes. Bila golongannya dibutuhkan, pakai PositionGrade::factory(), yang ikut membuat jabatannya.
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
