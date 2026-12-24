<?php

namespace Tests\Feature\Modules\Core;

use App\Modules\Core\Modules\ModuleFinder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use ReflectionProperty;

/** Menyalakan aplikasi dengan modul di tests/Fixtures/ModulFiktif/ sebagai pengganti app/Modules/. */
trait MemakaiModulFiktif
{
    public function createApplication(): Application
    {
        // Daftar jalur event statis dan tidak dikembalikan flushState() milik Laravel.
        $jalurEvent = new ReflectionProperty(EventServiceProvider::class, 'eventDiscoveryPaths');
        $semula = $jalurEvent->getValue();
        $this->beforeApplicationDestroyed(fn () => $jalurEvent->setValue(null, $semula));

        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $app->instance(ModuleFinder::class, new ModuleFinder(
            $app->basePath('tests/Fixtures/ModulFiktif'),
            'Tests\Fixtures\ModulFiktif',
        ));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
