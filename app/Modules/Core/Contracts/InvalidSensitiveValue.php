<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use RuntimeException;

/**
 * Nilai sensitif salah format, jadi tidak boleh disimpan.
 *
 * $reason tidak boleh memuat nilainya maupun potongannya, karena pesannya bisa tertulis ke log.
 */
final class InvalidSensitiveValue extends RuntimeException
{
    public function __construct(public readonly SensitiveValue $type, string $reason)
    {
        parent::__construct("{$type->label()} ditolak: {$reason}.");
    }
}
