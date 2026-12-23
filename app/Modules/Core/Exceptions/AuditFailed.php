<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/**
 * Catatan audit gagal ditulis, jadi perubahan datanya harus batal. Internal modul Core.
 *
 * Menggantikan QueryException dan sengaja tidak menyertakannya sebagai previous: baris DETAIL dari
 * PostgreSQL memuat isi baris, dan akan ikut tertulis ke log.
 */
final class AuditFailed extends RuntimeException
{
    public function __construct(public readonly string $sqlState)
    {
        parent::__construct("Audit gagal ditulis (SQLSTATE {$sqlState}). Perubahan datanya dibatalkan.");
    }
}
