<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\MasterData;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Mencatat golongan jabatan mulai tanggal tertentu, sampai perubahan berikutnya. Tanggalnya boleh sudah lewat
 * atau belum tiba. Internal modul Organization.
 */
final readonly class SetPositionGrade
{
    /**
     * @param  bool  $alreadyInUse  Golongannya sudah dipakai baris yang dikoreksi, jadi boleh nonaktif.
     *
     * @throws GradeRejected Sudah ada perubahan golongan jabatan ini pada tanggal yang sama.
     * @throws MasterDataRejected Golongannya nonaktif.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(Position $position, JobGrade $grade, DateTimeInterface $effectiveFrom, bool $alreadyInUse = false): PositionGrade
    {
        $change = new PositionGrade;
        $change->position()->associate($position);
        $change->jobGrade()->associate($grade);
        $change->setAttribute('effective_from', EffectiveDate::day($effectiveFrom));

        try {
            DB::transaction(function () use ($grade, $alreadyInUse, $change): void {
                if (! $alreadyInUse) {
                    MasterData::requireActive($grade);
                }

                $change->save();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa mencatat tanggal itu di antaranya.
            throw $exception->index === 'position_grades_position_id_effective_from_unique'
                ? new GradeRejected('Golongan jabatan ini sudah diubah pada tanggal yang sama. Koreksi perubahan yang sudah ada.')
                : $exception;
        }

        return $change;
    }
}
