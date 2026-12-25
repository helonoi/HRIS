<?php

namespace Database\Factories;

use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PositionGrade>
 */
class PositionGradeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'position_id' => Position::factory(),
            'job_grade_id' => JobGrade::factory(),
            'effective_from' => '2027-01-01',
        ];
    }
}
