<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Actions\SyncPermissions;
use Illuminate\Console\Command;

/** Dijalankan setiap kali ada halaman baru. Aman diulang. */
final class SyncPermissionsCommand extends Command
{
    protected $signature = 'core:sinkron-izin';

    protected $description = 'Membuat izin untuk halaman baru di panel, tanpa memberikannya ke peran mana pun';

    public function handle(SyncPermissions $sync): int
    {
        $created = $sync->handle();
        $this->info($created === [] ? 'Tidak ada izin baru.' : 'Izin baru: '.implode(', ', $created).'.');

        return self::SUCCESS;
    }
}
