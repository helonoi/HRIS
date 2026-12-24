<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use RuntimeException;

/**
 * Berkas gagal disimpan karena sebab di server, bukan karena berkasnya. Internal modul Core.
 *
 * $reason tidak boleh memuat nama, jalur, atau isi berkas, karena pesannya bisa tertulis ke log.
 * Exception penyebabnya juga sengaja tidak disertakan sebagai previous.
 */
final class FileStoreFailed extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Penyimpanan berkas gagal: {$reason}.");
    }
}
