<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/** Jenis data ini belum punya masa simpan yang berlaku. Pesannya boleh ditampilkan ke pengguna. Internal modul Core. */
final class RetentionPeriodMissing extends RuntimeException
{
    public function __construct(public readonly string $dataType)
    {
        parent::__construct("Masa simpan untuk jenis data {$dataType} belum diisi atau belum berlaku.");
    }
}
