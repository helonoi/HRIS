<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RegulationParameter;
use App\Modules\Core\Contracts\RegulationParameterEntry;
use App\Modules\Core\Contracts\RegulationParameterNotFound;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Membaca tabel `regulation_parameters`. Internal modul Core; pemanggil memakai RegulationParameter.
 *
 * Sengaja tanpa cache, karena cache bisa menyimpan tarif lama setelah impor.
 */
final readonly class DatabaseRegulationParameter implements RegulationParameter
{
    public function valueFor(string $code, DateTimeInterface $date): BigDecimal
    {
        return $this->entryFor($code, $date)->value;
    }

    public function entryFor(string $code, DateTimeInterface $date): RegulationParameterEntry
    {
        if ($date->format('H:i:s.u') !== '00:00:00.000000') {
            throw new InvalidArgumentException('Tanggal parameter regulasi tidak boleh membawa jam: '.$date->format('Y-m-d H:i:s.u e'));
        }

        $day = $date->format('Y-m-d');

        // Kode seperti ini tidak mungkin tersimpan. Driver memotong teks di karakter NUL, sehingga
        // "a\0b" akan cocok dengan "a", dan PostgreSQL menolak UTF-8 yang rusak.
        if (str_contains($code, "\0") || ! mb_check_encoding($code, 'UTF-8')) {
            throw new RegulationParameterNotFound($code, $day);
        }

        $rows = DB::table('regulation_parameters')
            ->where('kode', $code)
            ->where('berlaku_sejak', '<=', $day)
            ->where(fn (Builder $query) => $query->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $day))
            ->limit(2)
            ->get();

        if ($rows->count() > 1) {
            throw new UnexpectedValueException("Lebih dari satu baris parameter regulasi \"{$code}\" berlaku pada {$day}.");
        }

        $row = $rows->first() ?? throw new RegulationParameterNotFound($code, $day);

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
