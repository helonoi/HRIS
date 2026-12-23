<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Core\Modules\ModuleFinder;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Support\ServiceProvider;

/** Mendaftarkan isi app/Modules/, supaya modul baru tidak perlu mengubah file bersama. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singletonIf(ModuleFinder::class, fn (): ModuleFinder => new ModuleFinder(app_path('Modules'), 'App\Modules'));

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
