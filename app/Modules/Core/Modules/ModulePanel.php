<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use Filament\Panel;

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
    }
}
