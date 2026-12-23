<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/**
 * Baris yang lolos pemeriksaan ditolak database. Internal modul Core.
 *
 * Menggantikan QueryException dan sengaja tidak menyertakannya sebagai previous: pesannya memuat
 * seluruh isi baris, termasuk `diverifikasi_oleh`, dan akan ikut tertulis ke log.
 */
final class RegulationImportFailed extends RuntimeException
{
    public function __construct(public readonly string $sqlState)
    {
        parent::__construct("Database menolak baris parameter regulasi (SQLSTATE {$sqlState}). Isi tabel tidak berubah.");
    }
}
