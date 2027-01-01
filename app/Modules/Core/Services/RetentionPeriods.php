<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\RetentionPeriodMissing;
use App\Modules\Core\Models\RetentionPeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Membaca masa simpan yang berlaku hari ini di WIB. Tidak ada nilai bawaan: jenis data yang belum diatur selalu gagal.
 * Awal masa simpan ditulis sebagai tanggal berjam 00:00:00. Internal modul Core.
 */
final readonly class RetentionPeriods
{
    /**
     * Hari terakhir data itu masih disimpan.
     *
     * @throws RetentionPeriodMissing Belum ada masa simpan yang berlaku.
     * @throws InvalidArgumentException Awal masa simpan membawa jam selain 00:00:00.
     */
    public function endsOn(string $dataType, DateTimeInterface $startsOn): CarbonImmutable
    {
        return RetentionDates::endsOn($startsOn, $this->months($dataType));
    }

    /**
     * @throws RetentionPeriodMissing Belum ada masa simpan yang berlaku.
     * @throws InvalidArgumentException Awal masa simpan membawa jam selain 00:00:00.
     */
    public function isExpired(string $dataType, DateTimeInterface $startsOn): bool
    {
        return RetentionDates::isExpired($startsOn, $this->months($dataType));
    }

    /** Masa simpan dalam bulan yang berlaku pada tanggal itu, menurut yang tercatat sekarang. Null bila belum ada. */
    public function monthsOn(string $dataType, DateTimeInterface $date): ?int
    {
        return RetentionPeriod::query()
            ->where('data_type', $dataType)
            ->where('effective_from', '<=', $date->format('Y-m-d'))
            ->orderByDesc('effective_from')
            // Pada tanggal yang sama, yang terakhir dicatat menggantikan yang salah ketik.
            ->orderByDesc('id')
            ->value('months');
    }

    private function months(string $dataType): int
    {
        return $this->monthsOn($dataType, RetentionDates::today()) ?? throw new RetentionPeriodMissing($dataType);
    }
}
