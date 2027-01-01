<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\ValueObjects\Rupiah;
use Brick\Math\BigDecimal;

/** Bagian nominal yang jatuh di satu lapis, dan hasil kalinya dengan tarif lapis itu. */
final readonly class RegulationBracketPortion
{
    /**
     * @param  BigDecimal  $result  Dalam rupiah, tanpa pembulatan.
     */
    public function __construct(
        public RegulationBracket $bracket,
        public Rupiah $amount,
        public BigDecimal $result,
    ) {}
}
