<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/** Jenis berkas yang boleh disimpan. Nilainya tipe MIME. */
enum FileType: string
{
    case Pdf = 'application/pdf';

    case Jpeg = 'image/jpeg';

    case Png = 'image/png';
}
