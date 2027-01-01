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
     * @param  non-empty-list<FileType>  $allowed
     *
     * @throws FileRejected
     */
    public function check(#[SensitiveParameter] string $path, array $allowed = FileType::DOCUMENTS): FileType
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

        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->buffer($head);
        // CSV tidak punya tanda pengenal, jadi finfo hanya mengenalinya sebagai teks biasa.
        $type = $mime === 'text/plain' ? FileType::Csv : FileType::tryFrom($mime);

        if ($type === null || ! in_array($type, $allowed, true) || ! $this->matches($type, $head, $path)) {
            throw new FileRejected('isinya bukan '.self::list($allowed));
        }

        if (in_array($type, [FileType::Jpeg, FileType::Png], true) && ! $this->isImage($path, $type)) {
            throw new FileRejected('gambarnya rusak atau terpotong');
        }

        return $type;
    }

    private function matches(FileType $type, #[SensitiveParameter] string $head, #[SensitiveParameter] string $path): bool
    {
        return match ($type) {
            // finfo juga mengenali PDF yang didahului byte lain.
            FileType::Pdf => str_starts_with($head, '%PDF-'),
            FileType::Csv => $this->isUtf8Text($path),
            FileType::Jpeg, FileType::Png => true,
        };
    }

    /** Seluruh isinya dimuat, karena huruf yang rusak bisa ada di baris mana pun. */
    private function isUtf8Text(#[SensitiveParameter] string $path): bool
    {
        $text = @file_get_contents($path);

        return $text !== false && mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0");
    }

    private function isImage(#[SensitiveParameter] string $path, FileType $type): bool
    {
        $image = @getimagesize($path);

        // JPEG yang terpotong di segmen ukurannya tetap dianggap berhasil, dengan lebar atau tinggi 0.
        return $image !== false && $image['mime'] === $type->value && $image[0] > 0 && $image[1] > 0;
    }

    /** @param  non-empty-list<FileType>  $types */
    private static function list(array $types): string
    {
        $labels = array_map(fn (FileType $type): string => $type->label(), $types);
        $last = array_pop($labels);

        return match (count($labels)) {
            0 => $last,
            1 => "{$labels[0]} atau {$last}",
            default => implode(', ', $labels).", atau {$last}",
        };
    }
}
