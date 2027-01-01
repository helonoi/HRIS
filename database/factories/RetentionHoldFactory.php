<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Core\Enums\HoldReason;
use App\Modules\Core\Models\RetentionHold;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Penahanan aktif untuk semua jenis data, tanpa nomor perkara.
 *
 * @extends Factory<RetentionHold>
 */
class RetentionHoldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'data_type' => null,
            'reason' => HoldReason::IndustrialDispute,
            'placer_id' => User::factory(),
        ];
    }

    /** Dipasang kemarin, karena database menolak tanggal lepas sebelum tanggal pasang. */
    public function released(): static
    {
        return $this->state(['created_at' => now()->subDay(), 'released_at' => now(), 'releaser_id' => User::factory()]);
    }

    /** Nomor bawaannya sengaja jelas fiktif, supaya tidak terbaca sebagai perkara asli. */
    public function withCaseNumber(?string $number = '99/Uji/2099/PN Fiktif'): static
    {
        return $this->state(['case_number' => $number]);
    }
}
