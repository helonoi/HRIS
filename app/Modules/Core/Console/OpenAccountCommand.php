<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Models\User;
use App\Modules\Core\Actions\SwitchAccount;
use Illuminate\Console\Command;

final class OpenAccountCommand extends Command
{
    protected $signature = 'core:buka-akun
                            {email : Email pengguna yang akunnya dibuka lagi}';

    protected $description = 'Membuka lagi akun login yang ditutup core:tutup-akun, dengan peran yang sama';

    public function handle(SwitchAccount $switch): int
    {
        $user = User::query()->where('email', User::normalizeEmail((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('Email itu tidak terdaftar. Tidak ada yang diubah.');

            return self::FAILURE;
        }

        $this->info($switch->handle($user, open: true)
            ? 'Akun itu sekarang terbuka lagi, dengan peran yang sama.'
            : 'Akun itu memang sudah terbuka. Tidak ada yang diubah.');

        return self::SUCCESS;
    }
}
