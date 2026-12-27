<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Encryption\PiiReindexer;

/** Dijalankan manusia setelah PII_INDEX_KEY diganti. Urutannya ada di README.md. */
final class ReindexColumnsCommand extends EncryptedColumnsCommand
{
    protected $signature = 'data-pribadi:hitung-ulang-index';

    protected $description = 'Menghitung ulang semua index pencarian dengan PII_INDEX_KEY yang sekarang, hanya di mode pemeliharaan';

    public function handle(PiiReindexer $reindexer): int
    {
        if (! $this->laravel->isDownForMaintenance()) {
            $this->error('Aplikasi harus dalam mode pemeliharaan. Jalankan php artisan down lebih dulu. Belum ada index yang berubah.');

            return self::FAILURE;
        }

        $report = $reindexer->reindexAll();
        $this->show($report);

        if ($report->failures !== []) {
            $this->error('Dibatalkan, dan tidak ada satu index pun yang berubah. Pasang kembali PII_INDEX_KEY yang lama, perbaiki baris di atas, lalu ulangi.');

            return self::FAILURE;
        }

        // Dengan cache config yang lama, semua index terlihat sudah cocok.
        if ($report->total('dihitung ulang') === 0) {
            $this->warn('Semua index sudah cocok. Bila PII_INDEX_KEY baru saja diganti, buat ulang cache config lalu ulangi.');
        }

        return self::SUCCESS;
    }
}
