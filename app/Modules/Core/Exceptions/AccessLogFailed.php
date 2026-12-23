<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/**
 * Catatan akses gagal ditulis, jadi aksinya harus batal. Internal modul Core.
 *
 * Menggantikan QueryException dan sengaja tidak menyertakannya sebagai previous: pesannya memuat
 * IP dan user agent, dan akan ikut tertulis ke log.
 */
final class AccessLogFailed extends RuntimeException
{
    public function __construct(public readonly string $sqlState)
    {
        parent::__construct("Akses data pribadi gagal dicatat (SQLSTATE {$sqlState}).");
    }
}
