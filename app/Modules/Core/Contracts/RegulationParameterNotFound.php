<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use RuntimeException;

/** Kode parameter regulasi tidak ada, atau tidak berlaku pada tanggal yang diminta. */
final class RegulationParameterNotFound extends RuntimeException
{
    /**
     * @param  string  $date  Berbentuk YYYY-MM-DD.
     */
    public function __construct(public readonly string $parameterCode, public readonly string $date)
    {
        // Sebagai JSON, supaya karakter tak terlihat di kode yang salah ketik kelihatan di log.
        $printable = json_encode($parameterCode, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        parent::__construct("Parameter regulasi {$printable} tidak ada atau tidak berlaku pada {$date}.");
    }
}
