<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Models\User;
use App\Modules\Core\Actions\SwitchAccount;
use Illuminate\Console\Command;

final class CloseAccountCommand extends Command
{
    protected $signature = 'core:tutup-akun
                            {email : Email pengguna yang akunnya ditutup}';

    protected $description = 'Menutup akun login saat itu juga, termasuk sesinya yang masih terbuka';

    public function handle(SwitchAccount $switch): int
    {
        $user = User::query()->where('email', User::normalizeEmail((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('Email itu tidak terdaftar. Tidak ada yang diubah.');

            return self::FAILURE;
        }

        $this->info($switch->handle($user, open: false)
            ? 'Akun itu sekarang tertutup. Sesinya berhenti di permintaan berikutnya.'
            : 'Akun itu memang sudah tertutup. Tidak ada yang diubah.');

        return self::SUCCESS;
    }
}
