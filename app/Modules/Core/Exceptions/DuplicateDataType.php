<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/** Dua class memakai kode jenis data yang sama, jadi tidak pasti data mana yang akan dihapus. Internal modul Core. */
final class DuplicateDataType extends RuntimeException
{
    public function __construct(string $type, string $first, string $second)
    {
        parent::__construct("Kode jenis data ganda: {$type} dipakai {$first} dan {$second}. Ubah kode salah satunya.");
    }
}
