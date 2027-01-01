<?php

declare(strict_types=1);

namespace App\Modules\Core\Listeners;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Attributes\Singleton;

/**
 * Mengingat perintah artisan yang sedang berjalan, untuk kolom `context` di `audits`. Yang disimpan nama
 * yang didaftarkan class perintahnya, bukan teks yang diketik, jadi tidak pernah memuat argumen atau opsi.
 */
#[Singleton]
final class TrackArtisanCommand
{
    /** @var list<string> Lebih dari satu bila sebuah perintah memanggil Artisan::call(). */
    private array $running = [];

    public function handle(CommandStarting|CommandFinished $event): void
    {
        if ($event instanceof CommandStarting) {
            $this->running[] = $event->command;
        } elseif ($this->current() === $event->command) {
            // Tidak cocok bila listener lain menolak perintahnya sebelum tercatat di sini. Event selesainya tetap dikirim.
            array_pop($this->running);
        }
    }

    public function current(): ?string
    {
        return array_last($this->running);
    }
}
