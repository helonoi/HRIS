<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use PDOException;

/** Pengganti PDOException asli. Yang asli tidak disimpan sebagai `previous`, karena akan ikut tercetak ke log. */
final class CleanedPdoException extends PDOException
{
    /**
     * @param  array<int, int|string|null>  $errorInfo
     * @param  list<string>  $columns  kolom yang bertabrakan, untuk UniqueConstraintViolationException
     */
    public function __construct(string $message, int|string $code, array $errorInfo, public readonly array $columns)
    {
        parent::__construct($message);
        $this->code = $code; // SQLSTATE berupa teks, jadi tidak bisa lewat constructor.
        $this->errorInfo = $errorInfo;
    }
}
