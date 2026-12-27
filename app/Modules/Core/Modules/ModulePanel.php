<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use Filament\Panel;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;

/** Menambahkan resource, halaman, dan widget tiap modul ke satu panel Filament. Dipakai ModuleServiceProvider. */
final readonly class ModulePanel
{
    public function __construct(private ModuleFinder $finder) {}

    /** @throws InvalidModule */
    public function addTo(Panel $panel): void
    {
        // Isinya sudah ada di cache Filament, jadi folder modul tidak dipindai lagi. Di konsol selalu dipindai.
        if ($panel->hasCachedComponents()) {
            return;
        }

        foreach ($this->finder->filamentFolders() as $path => $namespace) {
            $panel
                ->discoverResources("{$path}/Resources", "{$namespace}\\Resources")
                ->discoverPages("{$path}/Pages", "{$namespace}\\Pages")
                ->discoverWidgets("{$path}/Widgets", "{$namespace}\\Widgets");
        }

        // Dijalankan Filament tepat sebelum mendaftarkan halaman dan resource, sesudah halaman login dan profil.
        $panel->authenticatedTenantRoutes($this->rejectDuplicateAddresses(...));
    }

    /**
     * Laravel hanya menyimpan route terakhir untuk satu alamat, tanpa pesan. Semua route didaftarkan di sini lebih
     * dulu, supaya yang dibandingkan alamat sebenarnya. Pendaftaran kedua oleh Filament hanya menimpanya.
     *
     * @throws DuplicatePanelAddress
     */
    private function rejectDuplicateAddresses(Panel $panel): void
    {
        $routes = fn (): array => Route::getRoutes()->getRoutesByMethod()['GET'] ?? [];
        $owners = array_map(fn (RegisteredRoute $route): string => $route->getActionName(), $routes());

        foreach ([...$panel->getPages(), ...$panel->getResources()] as $class) {
            $before = $routes();
            $class::registerRoutes($panel);

            foreach ($routes() as $address => $route) {
                if (! isset($before[$address])) {
                    $owners[$address] = $class;
                } elseif ($before[$address] !== $route) {
                    throw new DuplicatePanelAddress($address, $owners[$address], $class);
                }
            }
        }
    }
}
