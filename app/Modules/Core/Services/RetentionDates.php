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
     * Tanggal yang tertulis di objek, tanpa konversi zona waktu.
     *
     * @param  string  $label  sebutan tanggalnya di pesan penolakan
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, jadi mungkin sudah bergeser hari.
     */
    public static function day(DateTimeInterface $date, string $label): CarbonImmutable
    {
        if ($date->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException("{$label} tidak boleh membawa jam: ".$date->format('Y-m-d H:i:s.u e'));
        }

        return new CarbonImmutable($date->format('Y-m-d'), 'UTC');
    }

    /**
     * Hari terakhir data masih disimpan. Dihitung maju dari awalnya, karena hitungan mundur dari hari ini memberi hasil
     * lain di akhir bulan. Hasilnya sama dengan `date + interval` di PostgreSQL.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau lamanya nol atau negatif.
     */
    public static function endsOn(DateTimeInterface $startsOn, int $months): CarbonImmutable
    {
        $start = self::day($startsOn, 'Awal masa simpan');

        if ($months < 1) {
            throw new InvalidArgumentException("Masa simpan harus lebih dari nol bulan, bukan {$months}.");
        }

        return $start->addMonthsNoOverflow($months);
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
