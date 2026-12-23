<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use RuntimeException;

/** Internal modul Core. $reason menyebut nama variabelnya, tidak pernah isinya, karena bisa tertulis ke log. */
final class PiiKeyRejected extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Kunci data pribadi ditolak: {$reason}.");
    }
}
