<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use RuntimeException;

/** Internal modul Core. Menggantikan DecryptException, yang jejaknya merekam isi yang sedang dibuka. */
final class PiiDecryptionFailed extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Nilai terenkripsi gagal dibuka: {$reason}.");
    }
}
