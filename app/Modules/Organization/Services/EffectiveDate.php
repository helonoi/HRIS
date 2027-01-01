<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\BranchTimeZone;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** Membaca tanggal berlaku, dengan aturan yang sama seperti RegulationParameter. Internal modul Organization. */
final class EffectiveDate
{
    /**
     * Tanggal yang tertulis di objek, tanpa konversi zona waktu, berbentuk YYYY-MM-DD.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, jadi mungkin sudah bergeser hari karena zona waktu.
     */
    public static function day(DateTimeInterface $date): string
    {
        if ($date->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException('Tanggal berlaku tidak boleh membawa jam: '.$date->format('Y-m-d H:i:s.u e'));
        }

        return $date->format('Y-m-d');
    }

    /** Hari ini untuk data yang tidak terikat cabang, menurut WIT, yang paling dulu berganti hari. Berjam 00:00:00. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(BranchTimeZone::Jayapura->value);
    }
}
