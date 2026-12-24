<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use RuntimeException;

/** File di modul tidak berisi class yang sesuai letak dan tugasnya. Menghentikan semua perintah artisan. */
final class InvalidModule extends RuntimeException
{
    public function __construct(
        public readonly string $path,
        public readonly string $expectedClass,
        string $problem,
    ) {
        parent::__construct("Modul salah susun: {$path} harus berisi class {$expectedClass}, tetapi {$problem}.");
    }
}
