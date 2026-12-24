<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menambah golongan, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveJobGrade
{
    /**
     * @param  int  $rank  Yang lebih besar berarti lebih tinggi. Urutan tidak punya tanggal berlaku, jadi mengubahnya juga
     *                     mengubah perbandingan golongan di masa lalu.
     *
     * @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai.
     * @throws GradeRejected Urutan sudah dipakai golongan lain.
     */
    public function handle(string $name, int $rank, JobGrade $grade = new JobGrade): JobGrade
    {
        $grade->name = NameCleaner::clean($name);
        $grade->rank = $rank;

        try {
            $grade->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama atau urutan itu di antaranya.
            throw match ($exception->index) {
                'job_grades_name_unique' => new NameRejected('Nama golongan ini sudah dipakai.'),
                'job_grades_rank_unique' => new GradeRejected('Urutan ini sudah dipakai golongan lain.'),
                default => $exception,
            };
        }

        return $grade;
    }
}
