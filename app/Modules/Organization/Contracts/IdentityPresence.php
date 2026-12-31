<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

/** Nomor identitas mana yang terisi di data seorang karyawan. Sengaja tanpa nomornya. */
final readonly class IdentityPresence
{
    public function __construct(
        public bool $hasNik,
        public bool $hasNpwp,
    ) {}
}
