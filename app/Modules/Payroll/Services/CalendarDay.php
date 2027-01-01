<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use DateTimeInterface;
use InvalidArgumentException;

/** Membaca tanggal dari pemanggil, dengan aturan yang sama seperti RegulationParameter. Internal modul Payroll. */
final class CalendarDay
{
    /**
     * Tanggal yang tertulis di objek, tanpa konversi zona waktu, berbentuk YYYY-MM-DD.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, jadi mungkin sudah bergeser hari karena zona waktu.
     */
    public static function of(DateTimeInterface $date): string
    {
        if ($date->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException('Tanggal tidak boleh membawa jam: '.$date->format('Y-m-d H:i:s.u e'));
        }

        return $date->format('Y-m-d');
    }
}
