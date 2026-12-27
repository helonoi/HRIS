<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Core\Modules\ModuleFinder;
use App\Modules\Core\Modules\ModulePanel;
use Filament\Panel;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\ServiceProvider;

/** Mendaftarkan isi app/Modules/, supaya modul baru tidak perlu mengubah file bersama. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singletonIf(ModuleFinder::class, fn (): ModuleFinder => new ModuleFinder(app_path('Modules'), 'App\Modules'));

        // Baru dihitung saat Laravel mencari listener, jadi permintaan web dengan event:cache tidak memindai folder
        // modul. Tetap dipasang walau cache sudah ada, karena event:cache berikutnya mencari ulang dari daftar ini.
        EventServiceProvider::setEventDiscoveryPaths(LazyCollection::make(function () {
            yield app_path('Listeners');
            yield from $this->app->make(ModuleFinder::class)->listenerPaths();
        }));

        // Berjalan saat AdminPanelProvider memanggil `id()`, jadi panel lain tidak ikut terisi.
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === 'admin') {
                $this->app->make(ModulePanel::class)->addTo($panel);
            }
        });

        // Kernel konsol tidak dibuat di permintaan web, jadi folder modul tidak dipindai di sana. Pemindaian
        // tidak menunggu boot(), karena env:encrypt dan env:decrypt berjalan tanpa melewatinya.
        $this->callAfterResolving(KernelContract::class, function (Kernel $kernel): void {
            $finder = $this->app->make(ModuleFinder::class);
            $commands = $finder->commands();
            $scheduleFiles = $finder->scheduleFiles();

            $this->app->booted(function () use ($kernel, $commands, $scheduleFiles): void {
                $kernel->addCommands($commands);
                $kernel->addCommandRoutePaths($scheduleFiles);
            });
        });
    }
}
