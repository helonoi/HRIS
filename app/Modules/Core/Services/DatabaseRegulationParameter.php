<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RegulationParameter;
use App\Modules\Core\Contracts\RegulationParameterEntry;
use App\Modules\Core\Contracts\RegulationParameterNotFound;
use Brick\Math\BigDecimal;
use DateTimeInterface;
use UnexpectedValueException;

/** Membaca satu parameter dari database. Internal modul Core; pemanggil memakai RegulationParameter. */
final readonly class DatabaseRegulationParameter implements RegulationParameter
{
    public function __construct(private RegulationParameterRows $rows) {}

    public function valueFor(string $code, DateTimeInterface $date): BigDecimal
    {
        return $this->entryFor($code, $date)->value;
    }

    public function entryFor(string $code, DateTimeInterface $date): RegulationParameterEntry
    {
        $day = $this->rows->day($date);

        // Kode seperti ini tidak mungkin tersimpan. Driver memotong teks di karakter NUL, sehingga
        // "a\0b" akan cocok dengan "a", dan PostgreSQL menolak UTF-8 yang rusak.
        if (str_contains($code, "\0") || ! mb_check_encoding($code, 'UTF-8')) {
            throw new RegulationParameterNotFound($code, $day);
        }

        $rows = $this->rows->effectiveOn($day)->where('kode', $code)->limit(2)->get();

        if ($rows->count() > 1) {
            throw new UnexpectedValueException("Lebih dari satu baris parameter regulasi \"{$code}\" berlaku pada {$day}.");
        }

        return $this->rows->toEntry($rows->first() ?? throw new RegulationParameterNotFound($code, $day));
    }
}
