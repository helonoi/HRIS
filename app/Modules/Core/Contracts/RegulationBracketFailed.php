<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use RuntimeException;

/**
 * Tabel lapis tidak ada, bentuknya rusak, atau tidak bisa menjawab permintaannya.
 *
 * $problem tidak boleh memuat nominal yang dicari, karena gaji tidak boleh masuk log.
 */
final class RegulationBracketFailed extends RuntimeException
{
    /**
     * @param  string  $date  Berbentuk YYYY-MM-DD.
     */
    public function __construct(public readonly string $table, public readonly string $date, public readonly string $problem)
    {
        // Sebagai JSON, supaya karakter tak terlihat di nama yang salah ketik kelihatan di log.
        $printable = json_encode($table, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        parent::__construct("Tabel lapis {$printable} pada {$date}: {$problem}.");
    }
}
