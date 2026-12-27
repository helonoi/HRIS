<?php

namespace Tests\Feature\Modules\Core;

use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use ReflectionClass;

/** Pemeriksaan isi panel admin, dipakai untuk modul sungguhan dan modul fiktif. */
final class AlatUjiPanelModul
{
    /**
     * Resource, halaman, dan widget di seluruh folder modul, bukan hanya Filament/, supaya yang salah letak ikut
     * terbaca. Sengaja tidak memakai ModuleFinder.
     *
     * @return list<class-string>
     */
    public static function isiFolder(string $folder, string $namespace): array
    {
        $isi = [];

        foreach (File::allFiles($folder) as $file) {
            // File di Routes/ tidak berisi class, dan memuatnya berarti menjalankannya.
            if ($file->getExtension() !== 'php' || preg_match('#^[^/]+/Routes/#', $file->getRelativePathname()) === 1) {
                continue;
            }

            $class = $namespace.'\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\');

            if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            // Halaman dan widget milik resource didaftarkan resource-nya sendiri.
            if (is_subclass_of($class, Resource::class)
                || (is_subclass_of($class, Page::class) && ! is_subclass_of($class, ResourcePage::class))
                || (is_subclass_of($class, Widget::class) && ! str_contains($class, '\Filament\Resources\\'))) {
                $isi[] = $class;
            }
        }

        return $isi;
    }

    /** @return list<class-string> */
    public static function isiPanel(string $namespace): array
    {
        $panel = Filament::getPanel('admin');

        return array_values(array_filter(
            [...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()],
            fn (string $class): bool => str_starts_with($class, "{$namespace}\\"),
        ));
    }

    /**
     * Tanpa policy atau tanpa viewAny(), mode ketat membuat seluruh panel galat 500.
     *
     * @return list<class-string>
     */
    public static function resourceTanpaPolicy(): array
    {
        return array_values(array_filter(Filament::getPanel('admin')->getResources(), function (string $resource): bool {
            $policy = Gate::getPolicyFor($resource::getModel());

            return $policy === null || ! method_exists($policy, 'viewAny');
        }));
    }

    /** @return array<string, bool> alamat halaman panel, dan apakah login dua langkah diwajibkan di sana */
    public static function wajibLoginDuaLangkah(): array
    {
        $middleware = Filament::getPanel('admin')->getMultiFactorAuthenticationRequiredMiddleware();
        $alamat = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (is_subclass_of($route->getActionName(), Page::class)) {
                $alamat[$route->uri()] = in_array($middleware, Route::gatherRouteMiddleware($route), true);
            }
        }

        return $alamat;
    }
}
