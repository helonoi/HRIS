<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Models\User;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Models\File;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SensitiveParameter;
use Throwable;

/**
 * Menyimpan berkas ke disk `berkas` dengan uuid sebagai namanya, dan keterangannya ke tabel `files`.
 * Internal modul Core; pemanggil memakai FileVault.
 */
final readonly class EncryptedFileVault implements FileVault
{
    private const string DISK = 'berkas';

    public function __construct(
        private FileSealer $sealer,
        private Factory $disks,
        private LoggerInterface $log,
    ) {}

    public function store(#[SensitiveParameter] string $path, #[SensitiveParameter] string $ownerType, User $uploader): File
    {
        // Teksnya tidak diulang di pesan, karena bisa saja berisi NIK.
        if (! is_subclass_of($ownerType, Model::class)) {
            throw new InvalidArgumentException('Pemilik berkas harus nama class model.');
        }

        // Id yang tersimpan di database, bukan yang diisi pemanggil.
        $uploaderId = $uploader->exists ? $uploader->getRawOriginal($uploader->getKeyName()) : null;

        if (! is_int($uploaderId)) {
            throw new InvalidArgumentException('Pengunggah berkas harus tersimpan dan ber-id bilangan bulat.');
        }

        $file = new File;
        $file->uuid = $file->newUniqueId();
        [$sealed, $attributes] = $this->sealer->seal($path, $file->uuid);

        $file->forceFill([
            ...$attributes,
            // Ejaan resmi, karena PHP menerima nama class dengan huruf besar-kecil yang berbeda.
            'owner_type' => (new ReflectionClass($ownerType))->getName(),
            'uploader_id' => $uploaderId,
        ]);
        $this->save($file, $sealed);

        return $file;
    }

    /**
     * Barisnya disimpan lebih dulu, supaya kegagalan database tidak sempat menulis apa pun ke disk.
     *
     * @param  resource  $sealed
     */
    private function save(File $file, $sealed): void
    {
        $uuid = $file->uuid;
        $connection = $file->getConnection();

        $connection->transaction(function () use ($connection, $file, $uuid, $sealed): void {
            // Juga dijalankan bila transaksi pemanggil batal setelah store() selesai. Didaftarkan sebelum
            // menulis, karena penulisan yang gagal bisa meninggalkan berkas sebagian. Di luar transaksi,
            // afterRollBack() diam-diam tidak mendaftarkan apa pun.
            $connection->afterRollBack(fn () => $this->discard($uuid));

            // false berarti sebuah event listener membatalkannya.
            if (! $file->save()) {
                throw new FileStoreFailed('penyimpanan barisnya dibatalkan');
            }

            try {
                $this->disks->disk(self::DISK)->writeStream($uuid, $sealed);
            } catch (FilesystemException) {
                // Pesan aslinya memuat jalur di disk.
                throw new FileStoreFailed('disk berkas tidak bisa ditulis');
            }
        });
    }

    /** Tidak melempar exception, karena akan menutupi galat aslinya dan menghentikan callback lain. */
    private function discard(string $uuid): void
    {
        try {
            $this->disks->disk(self::DISK)->delete($uuid);
        } catch (Throwable) {
            $this->log->error('Berkas terenkripsi tanpa baris di tabel files gagal dibuang dari disk.', ['uuid' => $uuid]);
        }
    }
}
