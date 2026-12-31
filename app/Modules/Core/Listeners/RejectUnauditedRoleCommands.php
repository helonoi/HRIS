<?php

declare(strict_types=1);

namespace App\Modules\Core\Listeners;

use Illuminate\Console\Events\CommandStarting;
use RuntimeException;

/** Menolak perintah bawaan spatie/laravel-permission yang mengubah peran atau izin tanpa catatan di `audits`. */
final class RejectUnauditedRoleCommands
{
    private const array COMMANDS = ['permission:assign-role', 'permission:create-role', 'permission:create-permission'];

    /** Namanya sudah lengkap di sini, walau yang diketik disingkat. */
    public function handle(CommandStarting $event): void
    {
        if (in_array($event->command, self::COMMANDS, true)) {
            throw new RuntimeException("Perintah {$event->command} dimatikan, karena perubahannya tidak tercatat di audits. Untuk menunjuk system admin, pakai core:beri-system-admin.");
        }
    }
}
