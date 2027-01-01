<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Actions\GrantSystemAdmin;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class GrantSystemAdminCommand extends Command
{
    protected $signature = 'core:beri-system-admin
                            {email : Email pengguna yang sudah terdaftar}';

    protected $description = 'Menjadikan seorang pengguna system admin, yaitu pengelola akun dan peran';

    public function handle(GrantSystemAdmin $grant): int
    {
        try {
            $grant->handle((string) $this->argument('email'));
        } catch (ModelNotFoundException) {
            $this->error('Email itu tidak terdaftar. Tidak ada yang diubah.');

            return self::FAILURE;
        }

        $this->info('Pengguna itu sekarang system admin.');

        return self::SUCCESS;
    }
}
