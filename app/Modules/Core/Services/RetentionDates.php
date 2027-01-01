<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Hitungan tanggal masa simpan. Tanggal yang dikembalikan berjam 00:00:00 UTC, dan "hari ini" adalah tanggal di WIB.
 * Internal modul Core.
 */
final class RetentionDates
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today('Asia/Jakarta')->shiftTimezone('UTC');
    }

    /**
     * Hari terakhir data masih disimpan. Dihitung maju dari awalnya, karena hitungan mundur dari hari ini memberi hasil
     * lain di akhir bulan. Hasilnya sama dengan `date + interval` di PostgreSQL.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau lamanya nol atau negatif.
     */
    public static function endsOn(DateTimeInterface $startsOn, int $months): CarbonImmutable
    {
        if ($startsOn->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException('Awal masa simpan tidak boleh membawa jam: '.$startsOn->format('Y-m-d H:i:s.u e'));
        }

        if ($months < 1) {
            throw new InvalidArgumentException("Masa simpan harus lebih dari nol bulan, bukan {$months}.");
        }

        // Yang dipakai tanggal yang tertulis di objek, tanpa konversi zona waktu.
        return new CarbonImmutable($startsOn->format('Y-m-d'), 'UTC')->addMonthsNoOverflow($months);
    }

    /**
     * Tepat di batasnya belum habis.
     *
     * @throws InvalidArgumentException Sama seperti endsOn().
     */
    public static function isExpired(DateTimeInterface $startsOn, int $months): bool
    {
        return self::today()->greaterThan(self::endsOn($startsOn, $months));
    }
}
