<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use RuntimeException;

/** Dua class memakai alamat panel yang sama. Menghentikan aplikasi, karena salah satunya tidak akan pernah terbuka. */
final class DuplicatePanelAddress extends RuntimeException
{
    public function __construct(string $address, string $first, string $second)
    {
        parent::__construct("Alamat ganda di panel: /{$address} dipakai {$first} dan {$second}. Ubah \$slug salah satunya.");
    }
}
