<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RegulationParameterEntry;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Cara membaca tabel `regulation_parameters` menurut tanggal, dipakai bersama semua layanan parameter
 * regulasi di modul Core.
 *
 * Sengaja tanpa cache, karena cache bisa menyimpan tarif lama setelah impor.
 */
final readonly class RegulationParameterRows
{
    /**
     * @return string Tanggal yang tertulis di objek, tanpa konversi zona waktu, berbentuk YYYY-MM-DD.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function day(DateTimeInterface $date): string
    {
        if ($date->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException('Tanggal parameter regulasi tidak boleh membawa jam: '.$date->format('Y-m-d H:i:s.u e'));
        }

        return $date->format('Y-m-d');
    }

    /**
     * @param  string  $day  Dari day().
     */
    public function effectiveOn(string $day): Builder
    {
        return DB::table('regulation_parameters')
            ->where('berlaku_sejak', '<=', $day)
            ->where(fn (Builder $query) => $query->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $day));
    }

    public function toEntry(stdClass $row): RegulationParameterEntry
    {
        return new RegulationParameterEntry(
            code: $row->kode,
            name: $row->parameter,
            category: $row->kategori,
            value: BigDecimal::of($row->nilai),
            unit: $row->satuan,
            lowerBound: BigDecimal::ofNullable($row->batas_bawah),
            upperBound: BigDecimal::ofNullable($row->batas_atas),
            boundUnit: $row->satuan_batas,
            legalBasis: $row->dasar_hukum,
            source: $row->sumber,
            effectiveFrom: $this->date($row->berlaku_sejak),
            effectiveUntil: $row->berlaku_sampai === null ? null : $this->date($row->berlaku_sampai),
            verifiedAt: $this->date($row->tanggal_verifikasi),
        );
    }

    private function date(string $date): DateTimeImmutable
    {
        // UTC, karena di zona lain jam 00:00 bisa tidak ada pada hari jamnya dimajukan.
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }
}
