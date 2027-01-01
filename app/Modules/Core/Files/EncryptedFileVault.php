<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Contracts\OpenedFile;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Models\File;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SensitiveParameter;
use Throwable;

/**
 * Menyimpan berkas ke disk `berkas` dengan uuid sebagai namanya, dan keterangannya ke tabel `files`,
 * lalu membukanya lagi untuk yang berhak. Isi berkas yang dihapus dibuang FilePurger. Internal modul
 * Core; pemanggil memakai FileVault.
 */
final readonly class EncryptedFileVault implements FileVault
{
    public const string DISK = 'berkas';

    public function __construct(
        private FileSealer $sealer,
        private FileCipher $cipher,
        private Gate $gate,
        private AccessLogger $accessLog,
        private Factory $disks,
        private LoggerInterface $log,
    ) {}

    public function store(#[SensitiveParameter] string $path, #[SensitiveParameter] string $ownerType, User $uploader, ?DateTimeInterface $expiresAt = null, array $allowed = FileType::DOCUMENTS): File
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

        // Eloquent menyimpan jamnya tanpa zona waktu dan tanpa pecahan detik.
        $expiresAt = $expiresAt === null ? null : Carbon::instance($expiresAt)->utc()->startOfSecond();

        if ($expiresAt !== null && now()->gte($expiresAt)) {
            throw new InvalidArgumentException('Waktu kedaluwarsa berkas sudah lewat.');
        }

        $file = new File;
        $file->uuid = $file->newUniqueId();
        [$sealed, $attributes] = $this->sealer->seal($path, $file->uuid, $allowed);

        $file->forceFill([
            ...$attributes,
            // Ejaan resmi, karena PHP menerima nama class dengan huruf besar-kecil yang berbeda.
            'owner_type' => (new ReflectionClass($ownerType))->getName(),
            'uploader_id' => $uploaderId,
            'expires_at' => $expiresAt,
        ]);
        $this->save($file, $sealed);

        return $file;
    }

    public function open(string $uuid, ?User $reader, AccessAction $action = AccessAction::View): OpenedFile
    {
        $file = $this->find($uuid);

        if ($reader === null) {
            throw new AuthorizationException;
        }

        $this->gate->forUser($reader)->authorize('view', $file);

        if ($file->trashed() || ($file->expires_at !== null && now()->gte($file->expires_at))) {
            throw (new ModelNotFoundException)->setModel(File::class);
        }

        // Seluruh isinya sudah diperiksa saat baris ini selesai, jadi berkas rusak tidak ikut tercatat.
        $chunks = $this->cipher->open($this->sealed($file->uuid), (string) $file->wrapped_key, $file->uuid);
        $opened = new OpenedFile($file->id, $file->getAttribute('type'), $file->size, $chunks);
        $this->accessLog->record($reader, $action, $file);

        return $opened;
    }

    public function delete(string $uuid): void
    {
        // Lewat kueri: baris yang sudah terhapus tidak berubah, dan event listener tidak bisa membatalkannya.
        File::query()->whereKey($this->find($uuid)->getKey())->delete();
    }

    /** Baris yang terhapus ikut dicari, supaya yang tidak berhak mendapat jawaban yang sama untuk semua berkas. */
    private function find(string $uuid): File
    {
        // PostgreSQL menolak uuid yang salah bentuk dengan galat.
        $file = Str::isUuid($uuid) ? File::withTrashed()->where('uuid', $uuid)->first() : null;

        return $file ?? throw (new ModelNotFoundException)->setModel(File::class);
    }

    /** @return resource */
    private function sealed(string $uuid)
    {
        try {
            $sealed = $this->disks->disk(self::DISK)->readStream($uuid);
        } catch (FilesystemException) {
            // Pesan aslinya memuat jalur di disk.
            $sealed = null;
        }

        return $sealed ?? throw new FileCipherFailed('berkas tidak ada di disk atau tidak bisa dibaca');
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
