<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

use Brick\Math\RoundingMode;

/**
 * Aturan pembulatan ke rupiah bulat. Pemanggil selalu memilih salah satu; tidak ada nilai bawaan.
 */
enum RoundingRule
{
    /** Ke bawah, menuju minus tak hingga: 2,5 jadi 2 dan -2,5 jadi -3. */
    case Floor;

    /** Ke atas, menuju plus tak hingga: 2,5 jadi 3 dan -2,5 jadi -2. */
    case Ceiling;

    /** Menuju nol: 2,5 jadi 2 dan -2,5 jadi -2. */
    case TowardsZero;

    /** Terdekat; tepat setengah menjauhi nol: 2,5 jadi 3 dan -2,5 jadi -3. */
    case HalfAwayFromZero;

    public function toBrick(): RoundingMode
    {
        return match ($this) {
            self::Floor => RoundingMode::Floor,
            self::Ceiling => RoundingMode::Ceiling,
            self::TowardsZero => RoundingMode::Down,
            self::HalfAwayFromZero => RoundingMode::HalfUp,
        };
    }
}
