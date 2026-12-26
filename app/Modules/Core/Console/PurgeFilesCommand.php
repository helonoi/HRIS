<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Files\FilePurger;
use Illuminate\Console\Command;

/** Dijadwalkan di Routes/console.php modul ini. Aman dijalankan kapan saja. */
final class PurgeFilesCommand extends Command
{
    protected $signature = 'berkas:bersihkan';

    protected $description = 'Membuang isi dan kunci berkas yang sudah dihapus atau kedaluwarsa';

    public function handle(FilePurger $purger): int
    {
        ['purged' => $purged, 'failed' => $failed] = $purger->purge();
        $this->line("Berkas dibersihkan: {$purged}. Gagal: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
