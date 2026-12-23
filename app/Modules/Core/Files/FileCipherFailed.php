<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use RuntimeException;

/**
 * Berkas gagal dienkripsi atau dibuka. Internal modul Core.
 *
 * $reason tidak boleh memuat kunci, jalur, atau isi berkas, karena pesannya bisa tertulis ke log.
 * Exception penyebabnya juga sengaja tidak disertakan sebagai previous.
 */
final class FileCipherFailed extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Enkripsi berkas gagal: {$reason}.");
    }
}
