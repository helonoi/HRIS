<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use RuntimeException;

/**
 * Berkas ditolak pemeriksa. Internal modul Core.
 *
 * $reason tidak boleh memuat nama, jalur, atau isi berkas, karena pesannya bisa tertulis ke log.
 */
final class FileRejected extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Berkas ditolak: {$reason}.");
    }
}
