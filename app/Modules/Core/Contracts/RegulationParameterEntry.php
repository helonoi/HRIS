<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Satu parameter regulasi pada satu masa berlaku.
 *
 * Semua tanggal berjam 00:00:00, jadi bisa langsung dipakai lagi sebagai masukan RegulationParameter.
 */
final readonly class RegulationParameterEntry
{
    /**
     * @param  BigDecimal  $value  Dalam satuan $unit, jadi 4% adalah 4.
     * @param  ?BigDecimal  $lowerBound  Dalam satuan $boundUnit.
     * @param  ?BigDecimal  $upperBound  Dalam satuan $boundUnit.
     * @param  ?DateTimeImmutable  $effectiveUntil  Hari terakhir berlaku, atau `null` bila masih berlaku.
     */
    public function __construct(
        public string $code,
        public ?string $name,
        public ?string $category,
        public BigDecimal $value,
        public string $unit,
        public ?BigDecimal $lowerBound,
        public ?BigDecimal $upperBound,
        public ?string $boundUnit,
        public string $legalBasis,
        public ?string $source,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveUntil,
        public DateTimeImmutable $verifiedAt,
    ) {}
}
