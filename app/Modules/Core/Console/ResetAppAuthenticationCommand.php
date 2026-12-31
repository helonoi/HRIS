<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Models\User;
use App\Modules\Core\Actions\ResetAppAuthentication;
use App\Modules\Core\Enums\ResetReason;
use Illuminate\Console\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;

/** Pelaku, alasan, dan konfirmasinya hanya lewat tanya jawab, jadi tidak bisa dijalankan tanpa orang. */
final class ResetAppAuthenticationCommand extends Command
{
    protected $signature = 'core:reset-dua-langkah
                            {email : Email pengguna yang kehilangan HP dan kode pemulihannya}';

    protected $description = 'Mencabut login dua langkah seorang pengguna, mengganti passwordnya, dan mengakhiri sesinya';

    public function handle(ResetAppAuthentication $reset): int
    {
        $user = $this->findUser($this->argument('email'));

        if ($user === null) {
            return $this->reject('Email itu tidak terdaftar.');
        }

        $actor = $this->findUser($this->ask('Email akun Anda sendiri, untuk dicatat sebagai pelaku'));

        if ($actor === null) {
            return $this->reject('Email pelaku tidak terdaftar.');
        }

        $reason = $this->askReason();

        if ($reason === null) {
            return $this->reject('Alasan wajib dipilih.');
        }

        if (! $this->confirm('Password lamanya tidak berlaku lagi, dan semua sesinya berakhir. Lanjutkan?')) {
            return $this->reject('Dibatalkan.');
        }

        $password = $reset->handle($user, $actor, $reason);

        $this->info('Login dua langkah akun itu sudah dicabut, dan semua sesinya berakhir.');
        $this->line("Password sementara: {$password}");
        $this->warn('Password ini hanya tampil sekali. Sampaikan langsung ke pemiliknya, dan minta ia segera login.');

        return self::SUCCESS;
    }

    private function findUser(mixed $email): ?User
    {
        return is_string($email) ? User::query()->where('email', User::normalizeEmail($email))->first() : null;
    }

    private function askReason(): ?ResetReason
    {
        $labels = array_column(array_map(fn (ResetReason $reason): array => [$reason->value, $reason->label()], ResetReason::cases()), 1, 0);

        try {
            $answer = $this->choice('Alasan reset', $labels);
        } catch (ExceptionInterface) {
            // Pesannya memuat teks yang diketik, jadi tidak boleh sampai ke log.
            return null;
        }

        return is_string($answer) ? ResetReason::tryFrom($answer) : null;
    }

    private function reject(string $message): int
    {
        $this->error("{$message} Tidak ada yang diubah.");

        return self::FAILURE;
    }
}
