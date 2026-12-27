<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Memperbaiki salah input: membatalkan baris yang salah, lalu menambah penggantinya. Internal modul Organization. */
final readonly class CorrectPositionGrade
{
    public function __construct(private SetPositionGrade $setPositionGrade) {}

    /**
     * @return PositionGrade Baris penggantinya. $wrong bisa sudah basi, jadi dibaca ulang dan tidak ikut diubah.
     *
     * @throws GradeRejected Baris ini sudah dibatalkan, atau tanggal penggantinya sudah dipakai perubahan lain.
     * @throws MasterDataRejected Golongan penggantinya nonaktif, dan bukan golongan di baris yang salah.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(PositionGrade $wrong, JobGrade $grade, DateTimeInterface $effectiveFrom): PositionGrade
    {
        return DB::transaction(function () use ($wrong, $grade, $effectiveFrom): PositionGrade {
            // Jabatannya yang dikunci, bukan barisnya, supaya dua koreksi yang bertukar tanggal tidak saling menunggu.
            $position = Position::query()->lockForUpdate()->findOrFail($wrong->position_id);
            $current = PositionGrade::query()->findOrFail($wrong->id);

            if ($current->voided_at !== null) {
                throw new GradeRejected('Golongan ini sudah dikoreksi orang lain. Muat ulang halaman, lalu periksa lagi.');
            }

            $current->setAttribute('voided_at', now());
            $current->save();

            return $this->setPositionGrade->handle($position, $grade, $effectiveFrom, alreadyInUse: $grade->id === $current->job_grade_id);
        });
    }
}
