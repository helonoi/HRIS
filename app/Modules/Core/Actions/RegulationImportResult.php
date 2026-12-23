<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

/** Ringkasan impor parameter regulasi yang berhasil. Internal modul Core. */
final readonly class RegulationImportResult
{
    public function __construct(
        public int $rows,
        public int $codes,
        /** SHA-256 isi file, sama dengan kolom `hash_file`. */
        public string $hash,
    ) {}
}
