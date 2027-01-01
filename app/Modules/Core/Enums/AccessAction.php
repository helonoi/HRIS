<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

/** Yang dilakukan pelaku terhadap data pribadi. Nilainya disimpan di `access_logs.action`. */
enum AccessAction: string
{
    case View = 'lihat';

    case Export = 'ekspor';

    case Download = 'unduh';

    /** Membuka nilai yang tadinya disamarkan, misalnya NIK. */
    case Reveal = 'tampilkan';
}
