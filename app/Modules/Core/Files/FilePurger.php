<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Models\File;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Membuang isi dan kunci berkas yang dihapus atau kedaluwarsa. Barisnya tetap ada. Internal modul Core.
 *
 * Kunci terbungkus yang masih terisi berarti pembuangannya belum selesai, jadi berkas yang gagal atau
 * terputus diulang di putaran berikutnya. Kode lain yang menulis `wrapped_key` harus mensyaratkan nilai
 * lamanya di WHERE, supaya kunci yang sudah dikosongkan tidak terisi lagi.
 */
final readonly class FilePurger
{
    private const int CHUNK_ROWS = 500;

    private const int SAMPLE_ROWS = 20;

    public function __construct(private Factory $disks, private LoggerInterface $log) {}

    /** @return array{purged: int, failed: int} */
    public function purge(): array
    {
        $result = ['purged' => 0, 'failed' => 0];

        // Berurut menurut id: tiap baris dikunjungi paling banyak sekali, dan tidak ada yang terlewat saat
        // baris sebelumnya tidak lagi memenuhi syarat.
        $files = File::withTrashed()->whereNotNull('wrapped_key')
            ->where(fn (Builder $query) => $query->whereNotNull('deleted_at')->orWhere('expires_at', '<=', now()))
            ->select(['id', 'uuid', 'deleted_at'])
            ->lazyById(self::CHUNK_ROWS);

        foreach ($files as $file) {
            $problem = $this->discard($file);
            $result[$problem === null ? 'purged' : 'failed']++;

            if ($problem !== null) {
                $this->log->error("Isi berkas yang sudah dihapus gagal dibuang: {$problem}.", ['uuid' => $file->uuid]);
            }
        }

        return $result;
    }

    /** Mengembalikan alasan gagalnya. Pesan asli exception tidak dipakai, karena memuat jalur di disk. */
    private function discard(File $file): ?string
    {
        try {
            $disk = $this->disks->disk(EncryptedFileVault::DISK);

            if ($disk->exists($file->uuid)) {
                $disk->delete($file->uuid);
            } elseif ($this->isUnreachable($disk)) {
                return 'disk berkas tidak bisa dijangkau';
            }
        } catch (Throwable) {
            return 'isinya tidak bisa dihapus dari disk';
        }

        try {
            File::withTrashed()->whereKey($file->id)->update(['wrapped_key' => null, 'deleted_at' => $file->deleted_at ?? now()]);
        } catch (Throwable) {
            return 'barisnya tidak bisa diubah';
        }

        return null;
    }

    /**
     * Berkas yang tidak ada biasanya sisa putaran yang terputus. Tetapi disk yang terlepas juga terlihat
     * seperti itu, jadi berkas lain yang seharusnya masih ada dicari sebagai pembanding.
     */
    private function isUnreachable(Filesystem $disk): bool
    {
        $live = File::query()
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->oldest('id')->limit(self::SAMPLE_ROWS)->pluck('uuid');

        return $live->isNotEmpty() && ! $live->contains(fn (string $uuid): bool => $disk->exists($uuid));
    }
}
