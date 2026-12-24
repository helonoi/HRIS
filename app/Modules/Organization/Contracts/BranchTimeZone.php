<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

/** Zona waktu cabang. Nilainya disimpan di `branches.time_zone` dan dijaga CHECK di database. */
enum BranchTimeZone: string
{
    case Jakarta = 'Asia/Jakarta';

    case Makassar = 'Asia/Makassar';

    case Jayapura = 'Asia/Jayapura';

    public function label(): string
    {
        return match ($this) {
            self::Jakarta => 'WIB',
            self::Makassar => 'WITA',
            self::Jayapura => 'WIT',
        };
    }
}
