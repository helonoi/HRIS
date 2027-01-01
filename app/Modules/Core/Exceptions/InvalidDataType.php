<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/** Class jenis data belum lengkap, jadi masa simpannya tidak boleh diatur dulu. Internal modul Core. */
final class InvalidDataType extends RuntimeException
{
    public function __construct(string $class, string $problem)
    {
        parent::__construct("Jenis data salah susun: {$class} {$problem}.");
    }
}
