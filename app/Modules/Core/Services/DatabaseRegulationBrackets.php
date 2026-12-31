<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RegulationBracket;
use App\Modules\Core\Contracts\RegulationBracketCalculation;
use App\Modules\Core\Contracts\RegulationBrackets;
use App\Modules\Core\ValueObjects\Rupiah;
use DateTimeInterface;
use stdClass;

/** Membaca tabel lapis dari database. Internal modul Core; pemanggil memakai RegulationBrackets. */
final readonly class DatabaseRegulationBrackets implements RegulationBrackets
{
    public function __construct(private RegulationParameterRows $rows) {}

    public function bracketFor(string $table, Rupiah $amount, DateTimeInterface $date, string $boundUnit): RegulationBracket
    {
        return $this->read($table, $date)->bracketFor($amount, $boundUnit);
    }

    public function calculateByBracket(string $table, Rupiah $amount, DateTimeInterface $date, string $boundUnit): RegulationBracketCalculation
    {
        return $this->read($table, $date)->calculate($amount, $boundUnit);
    }

    /** Semua lapis dibaca dengan satu query, supaya tidak tercampur dengan hasil impor yang baru selesai. */
    private function read(string $table, DateTimeInterface $date): BracketTable
    {
        $day = $this->rows->day($date);

        // Query hanya menyaring awalan. Kode seperti "<tabel>.khusus.01" dibuang di sini, dan nama
        // tabel dicocokkan ulang karena driver memotong teks di karakter NUL.
        $entries = $this->rows->effectiveOn($day)
            ->whereRaw('starts_with(kode, ?)', ["{$table}."])
            ->get()
            ->filter(fn (stdClass $row): bool => preg_match('/^'.preg_quote($table, '/').'\.[0-9]+\z/', $row->kode) === 1)
            ->map($this->rows->toEntry(...))
            ->values();

        return BracketTable::fromEntries($table, $day, $entries->all());
    }
}
