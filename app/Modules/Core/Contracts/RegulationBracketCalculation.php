<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Brick\Math\BigDecimal;

/** Hasil hitungan berlapis. Pembulatan $total adalah urusan pemanggil. */
final readonly class RegulationBracketCalculation
{
    /**
     * @param  BigDecimal  $total  Dalam rupiah, tanpa pembulatan. Sama dengan jumlah `result` semua bagian.
     * @param  non-empty-list<RegulationBracketPortion>  $portions  Lapis yang tersentuh, dari yang terbawah.
     */
    public function __construct(
        public BigDecimal $total,
        public array $portions,
    ) {}
}
