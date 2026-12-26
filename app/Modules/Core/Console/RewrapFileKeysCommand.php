<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeyRewrapper;
use Illuminate\Console\Command;

/** Dijalankan manusia setelah FILES_KEY diganti. Urutannya ada di README.md. */
final class RewrapFileKeysCommand extends Command
{
    /** Selebihnya hanya dicetak dengan -v. */
    private const int MAX_LISTED = 100;

    protected $signature = 'berkas:bungkus-ulang-kunci';

    protected $description = 'Membungkus ulang kunci semua berkas dengan FILES_KEY yang sekarang, tanpa mengubah isinya';

    public function handle(FileKeyRewrapper $rewrapper): int
    {
        try {
            $result = $rewrapper->rewrapAll();
        } catch (FileCipherFailed $exception) {
            $this->error($exception->getMessage());
            $this->line('Belum ada kunci berkas yang diubah.');

            return self::FAILURE;
        }

        $failed = $result['failed'];
        $this->line("Dibungkus ulang: {$result['rewrapped']}");
        $this->line("Sudah memakai FILES_KEY yang sekarang: {$result['current']}");
        $this->line('Gagal: '.count($failed));

        // Dengan cache config yang lama, semua berkas terlihat sudah memakai kunci yang sekarang.
        if (blank(config('filesystems.encryption.previous_keys'))) {
            $this->warn('FILES_PREVIOUS_KEYS kosong. Bila FILES_KEY baru saja diganti, isi dengan kunci lamanya dan buat ulang cache config.');
        }

        if ($failed !== []) {
            $listed = $this->output->isVerbose() ? $failed : array_slice($failed, 0, self::MAX_LISTED);
            $rest = count($failed) - count($listed);

            $this->line('Id berkas yang gagal: '.implode(', ', $listed).($rest > 0 ? ", dan {$rest} lagi (semuanya tampil dengan -v)" : ''));
            $this->error('Kunci lama belum boleh dicabut, karena masih ada berkas yang gagal.');

            return self::FAILURE;
        }

        if ($result['rewrapped'] > 0) {
            $this->info('Jalankan sekali lagi sebelum mencabut kunci lama, sampai jumlah yang dibungkus ulang 0.');
        }

        return self::SUCCESS;
    }
}
