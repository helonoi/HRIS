<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RegulationBracket;
use App\Modules\Core\Contracts\RegulationBracketCalculation;
use App\Modules\Core\Contracts\RegulationBracketFailed;
use App\Modules\Core\Contracts\RegulationBracketPortion;
use App\Modules\Core\Contracts\RegulationParameterEntry;
use App\Modules\Core\ValueObjects\Rupiah;
use Brick\Math\BigDecimal;

/**
 * Satu tabel lapis pada satu tanggal, yang bentuknya sudah diperiksa. Internal modul Core; pemanggil
 * memakai RegulationBrackets.
 *
 * Setelah lolos pemeriksaan, lapisnya bersambung dari nol tanpa celah. Jadi nominal bulat yang tidak
 * negatif selalu masuk tepat satu lapis, kecuali bila melewati lapis teratas.
 */
final readonly class BracketTable
{
    /**
     * @param  non-empty-list<RegulationBracket>  $brackets  Urut dari batas bawah terkecil.
     */
    private function __construct(private string $name, private string $day, private array $brackets) {}

    /**
     * @param  string  $day  Berbentuk YYYY-MM-DD.
     * @param  list<RegulationParameterEntry>  $entries  Semua lapis yang berlaku pada $day, urutannya bebas.
     *
     * @throws RegulationBracketFailed Bentuk tabelnya rusak.
     */
    public static function fromEntries(string $name, string $day, array $entries): self
    {
        $fail = fn (string $problem): never => throw new RegulationBracketFailed($name, $day, $problem);
        $brackets = [];

        foreach ($entries as $entry) {
            if ($entry->boundUnit === null || $entry->boundUnit !== $entries[0]->boundUnit) {
                $fail('satuan_batas kosong atau tidak sama antar lapis');
            }

            // Hitungan berlapis hanya benar untuk persen.
            if ($entry->unit !== '%') {
                $fail("satuan {$entry->code} bukan %");
            }

            if ($entry->lowerBound === null) {
                $fail("{$entry->code} tanpa batas_bawah");
            }

            // Nominal bulat bisa jatuh di celah antara dua batas berpecahan.
            if (! self::isWhole($entry->lowerBound) || ($entry->upperBound !== null && ! self::isWhole($entry->upperBound))) {
                $fail("batas {$entry->code} bukan rupiah bulat");
            }

            $brackets[] = new RegulationBracket(
                code: $entry->code,
                rate: $entry->value,
                lowerBound: $entry->lowerBound,
                upperBound: $entry->upperBound,
                boundUnit: $entry->boundUnit,
                legalBasis: $entry->legalBasis,
            );
        }

        if ($brackets === []) {
            $fail('tidak ada lapis yang berlaku');
        }

        usort($brackets, fn (RegulationBracket $a, RegulationBracket $b): int => $a->lowerBound->compareTo($b->lowerBound));

        if (! $brackets[0]->lowerBound->isZero()) {
            $fail("lapis pertama, {$brackets[0]->code}, tidak mulai dari 0");
        }

        foreach (array_slice($brackets, 1) as $index => $bracket) {
            $previous = $brackets[$index];

            // Tanpa batas atas, lapis sebelumnya memuat semua nominal di atasnya, termasuk lapis ini.
            match ($previous->upperBound === null ? -1 : $bracket->lowerBound->compareTo($previous->upperBound->plus(1))) {
                -1 => $fail("{$previous->code} dan {$bracket->code} tumpang tindih"),
                0 => null,
                1 => $fail("ada celah antara {$previous->code} dan {$bracket->code}"),
            };
        }

        return new self($name, $day, $brackets);
    }

    /**
     * @throws RegulationBracketFailed Satuan batasnya berbeda, atau nominalnya di luar tabel.
     */
    public function bracketFor(Rupiah $amount, string $boundUnit): RegulationBracket
    {
        return array_last($this->touchedBy($amount, $boundUnit));
    }

    /**
     * @throws RegulationBracketFailed Satuan batasnya berbeda, atau nominalnya di luar tabel.
     */
    public function calculate(Rupiah $amount, string $boundUnit): RegulationBracketCalculation
    {
        $total = BigDecimal::zero();
        $portions = [];
        $counted = Rupiah::of(0);

        foreach ($this->touchedBy($amount, $boundUnit) as $bracket) {
            // Hanya lapis terakhir yang tidak terisi penuh. Batas atas lapis sebelumnya selalu di bawah nominal.
            $reached = $bracket->upperBound === null || $bracket->upperBound->isGreaterThan($amount->toInt())
                ? $amount
                : Rupiah::of((string) $bracket->upperBound->toBigInteger());

            $portion = $reached->minus($counted);
            $result = $bracket->rate->multipliedBy($portion->toInt())->withPointMovedLeft(2);

            $portions[] = new RegulationBracketPortion($bracket, $portion, $result);
            $total = $total->plus($result);
            $counted = $reached;
        }

        return new RegulationBracketCalculation($total, $portions);
    }

    /**
     * @return non-empty-list<RegulationBracket> Dari lapis pertama sampai lapis yang memuat nominalnya.
     */
    private function touchedBy(Rupiah $amount, string $boundUnit): array
    {
        $actual = $this->brackets[0]->boundUnit;

        if ($boundUnit !== $actual) {
            $this->fail("satuan batasnya \"{$actual}\", bukan \"{$boundUnit}\"");
        }

        if ($amount->isNegative()) {
            $this->fail('nominalnya negatif');
        }

        $top = array_last($this->brackets)->upperBound;

        if ($top !== null && $top->isLessThan($amount->toInt())) {
            $this->fail('nominalnya di atas lapis teratas');
        }

        return array_values(array_filter(
            $this->brackets,
            fn (RegulationBracket $bracket): bool => $bracket->lowerBound->isLessThanOrEqualTo($amount->toInt()),
        ));
    }

    private function fail(string $problem): never
    {
        throw new RegulationBracketFailed($this->name, $this->day, $problem);
    }

    private static function isWhole(BigDecimal $bound): bool
    {
        return $bound->getFractionalPart()->isZero();
    }
}
