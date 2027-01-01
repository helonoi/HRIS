<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Batas password salah untuk satu email, dari IP mana pun. Tempatnya dipesan sebelum password diperiksa dan
 * dikembalikan bila passwordnya benar. Bila baru dihitung setelah gagal, banyak percobaan serentak lolos sebelum
 * hitungannya naik.
 *
 * Tidak memakai RateLimiter: hitungannya dimulai dari nol setiap menit baru, sehingga 5 percobaan di akhir satu menit
 * bisa langsung disusul 5 lagi. Pengembalian tempat setelah menitnya berganti juga membuat hitungannya negatif.
 */
final readonly class PasswordAttempts
{
    /** Batas percobaan menurut lamanya dalam detik. */
    private const array LIMITS = [60 => 5, self::LONGEST => 20];

    private const int LONGEST = 3600;

    /** @return int 0 bila tempatnya didapat, atau berapa detik lagi boleh dicoba */
    public function reserve(string $email, string $ticket): int
    {
        return $this->change($email, function (array $attempts) use ($ticket): array {
            $now = now()->getTimestamp();
            $attempts = array_filter($attempts, fn (int $time): bool => $time > $now - self::LONGEST);
            $wait = 0;

            foreach (self::LIMITS as $seconds => $limit) {
                // Terurut dari yang paling lama. Tempat kosong bila percobaan ke-$limit dari belakang sudah lewat waktunya.
                $time = array_values($attempts)[count($attempts) - $limit] ?? null;
                $wait = max($wait, $time === null ? 0 : $time + $seconds - $now);
            }

            return [$wait === 0 ? [...$attempts, $ticket => $now] : $attempts, $wait];
        });
    }

    public function release(string $email, string $ticket): void
    {
        $this->change($email, fn (array $attempts): array => [array_diff_key($attempts, [$ticket => true]), 0]);
    }

    /** @param  Closure(array<string, int>): array{array<string, int>, int}  $change */
    private function change(string $email, Closure $change): int
    {
        // Memakai kunci aplikasi, supaya isi Redis tidak bisa dicocokkan dengan daftar email.
        $key = 'password-attempts:'.hash_hmac('sha256', $email, (string) config('app.key'));

        /** @var Lock $lock */
        $lock = Cache::lock("{$key}:lock", 5);

        try {
            return $lock->betweenBlockedAttemptsSleepFor(20)->block(3, function () use ($key, $change): int {
                [$attempts, $wait] = $change(Cache::get($key, []));
                Cache::put($key, $attempts, self::LONGEST);

                return $wait;
            });
        } catch (LockTimeoutException) {
            // Terlalu banyak yang mencoba email ini sekaligus. Ditolak, bukan diloloskan.
            return 1;
        }
    }
}
