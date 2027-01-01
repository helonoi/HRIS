<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Contracts\FileType;
use SensitiveParameter;

/**
 * Memeriksa berkas lalu mengenkripsinya ke berkas sementara. Internal modul Core.
 *
 * Yang diperiksa dan yang dienkripsi adalah salinan yang sama, sehingga perubahan pada berkas aslinya
 * di antara keduanya tidak berpengaruh.
 *
 * Warning PHP diredam dengan @ karena bisa memuat jalur; kegagalannya diperiksa dari nilai balik.
 */
final readonly class FileSealer
{
    public function __construct(private FileChecker $checker, private FileCipher $cipher) {}

    /**
     * Mengembalikan isi terenkripsi, siap dibaca dari awal, dan keterangannya. `size` ukuran isi aslinya.
     *
     * @param  non-empty-list<FileType>  $allowed
     * @return array{resource, array{type: FileType, size: int, wrapped_key: string}}
     *
     * @throws FileRejected
     * @throws FileCipherFailed
     * @throws FileStoreFailed
     */
    public function seal(#[SensitiveParameter] string $path, string $uuid, array $allowed = FileType::DOCUMENTS): array
    {
        $sealed = $this->temporaryFile();
        $copy = $this->temporaryFile();

        try {
            $size = $this->copy($path, $copy);
            $type = $this->checker->check(stream_get_meta_data($copy)['uri'], $allowed);
            rewind($copy);
            $wrappedKey = $this->cipher->encrypt($copy, $sealed, $uuid);
        } finally {
            // Menutupnya juga menghapusnya. Tidak ditunggu terhapus sendiri, karena jejak exception
            // bisa menahannya selama exception itu masih dipegang.
            fclose($copy);
        }

        rewind($sealed);

        return [$sealed, ['type' => $type, 'size' => $size, 'wrapped_key' => $wrappedKey]];
    }

    /** @param  resource  $copy */
    private function copy(#[SensitiveParameter] string $path, $copy): int
    {
        // Folder bisa dibuka fopen(), dan FIFO membuatnya menunggu.
        $source = is_file($path) ? @fopen($path, 'rb') : false;

        if ($source === false) {
            throw new FileRejected('tidak ada atau tidak bisa dibaca');
        }

        // Satu byte lebih sudah cukup supaya FileChecker menolak berkas yang terlalu besar.
        $limit = FileChecker::MAX_BYTES + 1;
        $size = fstat($source)['size'] ?? 0;
        $copied = @stream_copy_to_stream($source, $copy, $limit);
        fclose($source);

        // Sumber yang gagal dibaca di tengah terlihat seperti berkas yang habis.
        if ($copied !== min($size, $limit)) {
            throw new FileStoreFailed('berkas sumber tidak tersalin utuh ke folder sementara');
        }

        return $copied;
    }

    /**
     * Hanya bisa dibaca aplikasi (0600), dan terhapus saat ditutup atau saat prosesnya selesai.
     *
     * @return resource
     */
    private function temporaryFile()
    {
        return @tmpfile() ?: throw new FileStoreFailed('berkas sementara tidak bisa dibuat');
    }
}
