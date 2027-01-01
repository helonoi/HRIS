<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/** Jenis berkas yang boleh disimpan. Nilainya tipe MIME. */
enum FileType: string
{
    case Pdf = 'application/pdf';

    case Jpeg = 'image/jpeg';

    case Png = 'image/png';

    /** Teks berkolom yang tersimpan sebagai UTF-8. Hanya diterima bila pemanggilnya menyebutnya. */
    case Csv = 'text/csv';

    /** Yang diterima bila pemanggil tidak menyebut jenisnya. */
    public const array DOCUMENTS = [self::Pdf, self::Jpeg, self::Png];

    /** Akhiran nama berkas, tanpa titik. */
    public function extension(): string
    {
        return match ($this) {
            self::Pdf => 'pdf',
            self::Jpeg => 'jpg',
            self::Png => 'png',
            self::Csv => 'csv',
        };
    }

    /** Sebutannya di pesan untuk pengguna. CSV mengikuti nama di menu simpan Excel. */
    public function label(): string
    {
        return match ($this) {
            self::Pdf => 'PDF',
            self::Jpeg => 'JPEG',
            self::Png => 'PNG',
            self::Csv => 'CSV UTF-8',
        };
    }
}
