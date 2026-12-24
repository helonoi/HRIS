<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use RuntimeException;

/**
 * Berkas ditolak pemeriksa, jadi tidak disimpan.
 *
 * $reason tidak boleh memuat nama, jalur, atau isi berkas, karena pesannya bisa tertulis ke log.
 */
final class FileRejected extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Berkas ditolak: {$reason}.");
    }
}
