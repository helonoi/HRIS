<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\PositionGradeEntry;
use App\Modules\Organization\Contracts\PositionGrades;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Membaca riwayat golongan jabatan. Internal modul Organization; pemanggil memakai PositionGrades. */
final readonly class DatabasePositionGrades implements PositionGrades
{
    public function gradeFor(int $positionId, DateTimeInterface $date): ?PositionGradeEntry
    {
        return $this->gradesFor([$positionId], $date)[$positionId];
    }

    public function gradesFor(array $positionIds, DateTimeInterface $date): array
    {
        $day = EffectiveDate::day($date);

        // Mulai dari jabatannya, supaya jabatan tanpa golongan pada hari itu berbeda dari jabatan yang tidak ada.
        $rows = DB::table('positions')
            ->leftJoin('position_grades', fn (JoinClause $join) => $join->on('position_grades.position_id', 'positions.id')
                ->whereNull('position_grades.voided_at')
                ->where('position_grades.effective_from', '<=', $day))
            ->leftJoin('job_grades', 'job_grades.id', 'position_grades.job_grade_id')
            // Tanpa parameter per id, yang jumlahnya dibatasi PostgreSQL.
            ->whereIntegerInRaw('positions.id', $positionIds)
            ->distinct('positions.id')
            ->orderBy('positions.id')
            ->orderByDesc('position_grades.effective_from')
            ->get(['positions.id', 'position_grades.job_grade_id', 'position_grades.effective_from', 'job_grades.name', 'job_grades.rank']);

        $grades = [];

        foreach ($rows as $row) {
            $grades[$row->id] = $row->job_grade_id === null ? null : new PositionGradeEntry(
                jobGradeId: $row->job_grade_id,
                name: $row->name,
                rank: $row->rank,
                // UTC, karena di zona lain jam 00:00 bisa tidak ada pada hari jamnya dimajukan.
                effectiveFrom: new DateTimeImmutable($row->effective_from, new DateTimeZone('UTC')),
            );
        }

        $missing = array_diff($positionIds, array_keys($grades));

        return $missing === [] ? $grades : throw new InvalidArgumentException('Jabatan tidak ada: '.implode(', ', $missing));
    }
}
