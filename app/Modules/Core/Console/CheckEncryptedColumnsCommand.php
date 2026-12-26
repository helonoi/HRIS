<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Encryption\PiiColumnChecker;

/** Aman dijalankan kapan saja, karena hanya membaca. */
final class CheckEncryptedColumnsCommand extends EncryptedColumnsCommand
{
    protected $signature = 'data-pribadi:periksa';

    protected $description = 'Memeriksa bahwa semua nilai terenkripsi masih terbaca dan bisa dicari, tanpa mengubah apa pun';

    public function handle(PiiColumnChecker $checker): int
    {
        $report = $checker->checkAll();
        $this->show($report);

        if ($report->total('masih memakai kunci lama') > 0) {
            $this->warn('Kunci di PII_PREVIOUS_KEYS belum boleh dicabut, karena masih ada nilai yang memakainya.');
        }

        if ($report->total('index tidak cocok') > 0) {
            $this->warn('Index yang tidak cocok diperbaiki dengan data-pribadi:hitung-ulang-index. Data itu tidak ditemukan pencarian, dan nomor ganda tidak tertolak.');
        }

        if ($report->failures !== []) {
            $this->error('Ada nilai yang bermasalah. Kunci lama belum boleh dicabut.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
