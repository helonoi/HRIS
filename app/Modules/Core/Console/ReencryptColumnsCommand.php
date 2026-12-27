<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Encryption\PiiReencrypter;

/** Dijalankan manusia setelah PII_KEY diganti. Urutannya ada di README.md. */
final class ReencryptColumnsCommand extends EncryptedColumnsCommand
{
    protected $signature = 'data-pribadi:enkripsi-ulang';

    protected $description = 'Mengenkripsi ulang semua nilai terenkripsi dengan PII_KEY yang sekarang, selagi aplikasi tetap dipakai';

    public function handle(PiiReencrypter $reencrypter): int
    {
        $report = $reencrypter->reencryptAll();
        $this->show($report);

        // Dengan cache config yang lama, semua nilai terlihat sudah memakai kunci yang sekarang.
        if (blank(config('pii.previous_keys'))) {
            $this->warn('PII_PREVIOUS_KEYS kosong. Bila PII_KEY baru saja diganti, isi dengan kunci lamanya dan buat ulang cache config.');
        }

        if ($report->failures !== []) {
            $this->error('Kunci lama belum boleh dicabut, karena masih ada nilai yang gagal.');

            return self::FAILURE;
        }

        if ($report->total('dienkripsi ulang') > 0) {
            $this->info('Jalankan sekali lagi sebelum mencabut kunci lama, sampai jumlah yang dienkripsi ulang 0.');
        }

        return self::SUCCESS;
    }
}
