<?php

declare(strict_types=1);

namespace App\Modules\Core\Listeners;

use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Livewire\Component;
use Livewire\EventBus;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

use function Livewire\store;

/**
 * Mengingat halaman asal komponen Livewire, untuk kolom `context` di `audits`. Semua perubahan di panel dikirim
 * ke satu alamat Livewire, jadi route permintaannya tidak menunjukkan halamannya.
 *
 * Polanya ditempelkan ke komponennya, dan dibaca dari komponen yang sedang diproses Livewire. Tidak ada yang
 * disimpan di luar itu, jadi tidak ada yang tertinggal ke komponen atau permintaan berikutnya.
 */
final class TrackLivewirePage
{
    /** Berjalan di setiap permintaan. Pengait lama dilepas dulu, supaya tidak menumpuk di proses yang hidup lama. */
    public function handle(RouteMatched $event): void
    {
        $bus = app(EventBus::class);
        $bus->off('hydrate', [self::class, 'remember']);
        // Mendahului hydrate() dan boot() milik komponen, yang bisa ikut menulis data.
        $bus->before('hydrate', [self::class, 'remember']);
    }

    /**
     * Dipanggil Livewire sesudah checksum snapshot-nya cocok.
     *
     * @param  array<string, mixed>  $memo
     */
    public static function remember(Component $component, array $memo): void
    {
        store($component)->set(self::class, data_get($memo, 'route.uri'));
    }

    /** Pola route halaman, atau null di luar pembaruan Livewire dan bila polanya tidak terdaftar. */
    public static function current(): ?string
    {
        // Komponen yang baru dibuat di tengah pembaruan memakai halaman komponen yang memuatnya.
        foreach (array_reverse(HandleComponents::$componentStack) as $component) {
            $uri = store($component)->get(self::class);

            if ($uri !== null) {
                return array_any(Router::getRoutes()->getRoutes(), fn (Route $route): bool => $route->uri() === $uri) ? $uri : null;
            }
        }

        return null;
    }
}
