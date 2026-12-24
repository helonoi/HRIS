<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Contracts\FileType;
use finfo;
use SensitiveParameter;

/**
 * Memeriksa ukuran dan jenis berkas dari isinya. Ekstensi dan jenis dari browser tidak dipakai.
 * Internal modul Core.
 *
 * Warning PHP diredam dengan @ karena memuat jalur berkas; kegagalannya diperiksa dari nilai balik.
 */
final class FileChecker
{
    /** 10 MiB. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    // finfo::file() bisa memakai belasan MiB memori, jadi finfo hanya diberi potongan awal ini.
    private const int HEAD_BYTES = 8192;

    /**
     * @throws FileRejected
     */
    public function check(#[SensitiveParameter] string $path): FileType
    {
        // Folder bisa dibuka fopen(), dan FIFO membuatnya menunggu.
        $handle = is_file($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            throw new FileRejected('tidak ada atau tidak bisa dibaca');
        }

        // Ukuran berkas yang sedang dibuka, bukan angka dari cache stat seperti filesize().
        $size = fstat($handle)['size'] ?? 0;

        if ($size === 0) {
            throw new FileRejected('kosong');
        }

        if ($size > self::MAX_BYTES) {
            throw new FileRejected('lebih besar dari 10 MiB');
        }

        $head = (string) @fread($handle, self::HEAD_BYTES);
        fclose($handle);

        $type = FileType::tryFrom((string) new finfo(FILEINFO_MIME_TYPE)->buffer($head));

        // finfo juga mengenali PDF yang didahului byte lain.
        if ($type === null || ($type === FileType::Pdf && ! str_starts_with($head, '%PDF-'))) {
            throw new FileRejected('isinya bukan PDF, JPEG, atau PNG');
        }

        if ($type !== FileType::Pdf && ! $this->isImage($path, $type)) {
            throw new FileRejected('gambarnya rusak atau terpotong');
        }

        return $type;
    }

    private function isImage(#[SensitiveParameter] string $path, FileType $type): bool
    {
        $image = @getimagesize($path);

        // JPEG yang terpotong di segmen ukurannya tetap dianggap berhasil, dengan lebar atau tinggi 0.
        return $image !== false && $image['mime'] === $type->value && $image[0] > 0 && $image[1] > 0;
    }
}
