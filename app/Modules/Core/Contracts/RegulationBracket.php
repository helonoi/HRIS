<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Brick\Math\BigDecimal;

/** Satu lapis dari tabel tarif berlapis. Kedua batasnya rupiah bulat dan termasuk di dalam lapis. */
final readonly class RegulationBracket
{
    /**
     * @param  BigDecimal  $rate  Dalam persen, jadi 4% adalah 4.
     * @param  ?BigDecimal  $upperBound  `null` bila lapis ini tidak punya batas atas.
     */
    public function __construct(
        public string $code,
        public BigDecimal $rate,
        public BigDecimal $lowerBound,
        public ?BigDecimal $upperBound,
        public string $boundUnit,
        public string $legalBasis,
    ) {}
}
