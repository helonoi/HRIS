<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use App\Modules\Core\Contracts\RetentionType;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Widgets\Widget;
use Illuminate\Console\Command;
use Illuminate\Support\Reflector;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;

/** Setiap folder langsung di bawah $path adalah satu modul. Dipakai ModuleServiceProvider dan RetainedDataTypes. */
final readonly class ModuleFinder
{
    public function __construct(private string $path, private string $namespace) {}

    /**
     * Perintah artisan di Console/, termasuk subfoldernya.
     *
     * @return list<class-string<Command>>
     *
     * @throws InvalidModule
     */
    public function commands(): array
    {
        $commands = [];

        foreach ($this->classes('Console') as $class) {
            if (is_subclass_of($class, Command::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $commands[] = $class;
            }
        }

        return $commands;
    }

    /**
     * Jenis data yang punya masa simpan, di Services/ termasuk subfoldernya.
     *
     * @return list<class-string<RetentionType>>
     *
     * @throws InvalidModule
     */
    public function retentionTypes(): array
    {
        return array_values(array_filter(
            iterator_to_array($this->classes('Services')),
            fn (string $class): bool => is_subclass_of($class, RetentionType::class) && ! new ReflectionClass($class)->isAbstract(),
        ));
    }

    /** @return list<string> */
    public function scheduleFiles(): array
    {
        return array_keys(iterator_to_array($this->files('#^[^/]+/Routes/console\.php$#')));
    }

    /**
     * Folder Listeners/ tiap modul, untuk penemuan event Laravel. Isinya diperiksa di sini, karena Laravel
     * melewati listener yang salah tanpa pesan. Class abstrak, interface, trait, dan enum boleh ada.
     *
     * @return list<string>
     *
     * @throws InvalidModule
     */
    public function listenerPaths(): array
    {
        $paths = glob("{$this->path}/*/Listeners", GLOB_ONLYDIR) ?: [];

        // Tanpa folder Listeners/, isi modul tidak perlu dibaca.
        foreach ($paths === [] ? [] : $this->classes('Listeners') as $path => $class) {
            $reflection = new ReflectionClass($class);
            $problem = $reflection->isInstantiable() ? $this->listenerProblem($reflection) : null;

            if ($problem !== null) {
                throw new InvalidModule($path, $class, $problem);
            }
        }

        return $paths;
    }

    /**
     * Alasan Laravel tidak akan menjalankan listener ini, atau null bila tidak ada masalah.
     *
     * @param  ReflectionClass<object>  $listener
     */
    private function listenerProblem(ReflectionClass $listener): ?string
    {
        // DiscoverEvents menebak nama class dari nama file dengan Str::camel(), yang membuang garis bawah.
        if (str_contains($listener->name, '_')) {
            return 'nama class atau foldernya memuat garis bawah, sehingga tidak ditemukan Laravel';
        }

        $handlers = array_filter(
            $listener->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method): bool => str_starts_with($method->name, 'handle') || $method->name === '__invoke',
        );

        foreach ($handlers as $handler) {
            $parameter = $handler->getParameters()[0] ?? null;
            $events = $parameter === null ? [] : Reflector::getParameterClassNames($parameter);

            if ($events === []) {
                return "parameter pertama {$handler->name}() tidak bertipe event";
            }

            // Lupa menulis `use` membuat tipenya menunjuk class yang tidak ada, dan listener tidak pernah berjalan.
            foreach ($events as $event) {
                if (! class_exists($event) && ! interface_exists($event)) {
                    return "event {$event} di {$handler->name}() tidak ada";
                }
            }
        }

        return $handlers === [] ? 'tidak ada method public handle() atau __invoke()' : null;
    }

    /**
     * Folder Filament/ tiap modul dan namespace-nya, untuk penemuan komponen Filament. Isinya diperiksa di sini,
     * karena Filament melewati resource, halaman, dan widget yang salah letak tanpa pesan.
     *
     * @return array<string, string>
     *
     * @throws InvalidModule
     */
    public function filamentFolders(): array
    {
        $folders = [];

        foreach (glob("{$this->path}/*/Filament", GLOB_ONLYDIR) ?: [] as $path) {
            $folders[$path] = $this->namespace.'\\'.basename(dirname($path)).'\Filament';
        }

        foreach ($folders === [] ? [] : $this->classes('Filament') as $path => $class) {
            $problem = (new ReflectionClass($class))->isInstantiable() ? $this->filamentProblem($class) : null;

            if ($problem !== null) {
                throw new InvalidModule($path, $class, $problem);
            }
        }

        return $folders;
    }

    /**
     * Alasan class ini tidak akan muncul di panel, atau null bila tidak ada masalah.
     *
     * @param  class-string  $class
     */
    private function filamentProblem(string $class): ?string
    {
        // <Modul>\Filament\<Folder>\...
        $folder = explode('\\', substr($class, strlen($this->namespace) + 1))[2];

        [$kind, $allowed] = match (true) {
            is_subclass_of($class, Resource::class) => ['resource', ['Resources']],
            is_subclass_of($class, ResourcePage::class) => ['halaman resource', ['Resources']],
            is_subclass_of($class, Page::class) => ['halaman panel', ['Pages']],
            // Widget milik resource tampil di halaman resource itu, bukan di dasbor.
            is_subclass_of($class, Widget::class) => ['widget', ['Widgets', 'Resources']],
            default => ['', []],
        };

        if ($kind !== '') {
            return in_array($folder, $allowed, true) ? null
                : "class itu {$kind}, yang tempatnya di Filament/".implode('/ atau Filament/', $allowed).'/';
        }

        // Resources/ juga berisi skema form, tabel, dan relation manager, jadi di sana yang dikenali namanya.
        $parent = match (true) {
            $folder === 'Pages' => Page::class,
            $folder === 'Widgets' => Widget::class,
            $folder === 'Resources' && str_ends_with($class, 'Resource') => Resource::class,
            default => null,
        };

        return $parent === null ? null : "class itu bukan turunan {$parent}";
    }

    /**
     * Semua class di folder itu, termasuk subfoldernya, setelah dipastikan sesuai letaknya.
     *
     * @return iterable<string, class-string>
     *
     * @throws InvalidModule
     */
    private function classes(string $folder): iterable
    {
        foreach ($this->files("#^[^/]+/{$folder}/.+\.php$#") as $path => $file) {
            $class = $this->namespace.'\\'.strtr(substr($file->getRelativePathname(), 0, -strlen('.php')), '/', '\\');
            $this->load($path, $class);

            yield $path => $class;
        }
    }

    private function files(string $pattern): Finder
    {
        return Finder::create()->files()->in($this->path)->path($pattern)->sortByName();
    }

    /**
     * Nama class dibaca dari isi file sebelum dimuat. PHP tidak membedakan huruf besar-kecil nama class, dan
     * memuat file yang class-nya sudah ada berakhir dengan "Cannot declare class", yang tidak bisa ditangkap.
     */
    private function load(string $path, string $class): void
    {
        $declared = $this->declaredClasses((string) file_get_contents($path));

        if (! in_array($class, $declared, true)) {
            throw new InvalidModule($path, $class, 'isinya '.($declared === [] ? 'tanpa class' : implode(', ', $declared)));
        }

        // Autoload cukup sekali, di pemeriksaan pertama.
        if (! class_exists($class) && ! interface_exists($class, false) && ! trait_exists($class, false)) {
            throw new InvalidModule($path, $class, 'class itu tidak bisa dimuat. Jalankan composer dump-autoload');
        }
    }

    /** @return list<string> */
    private function declaredClasses(string $code): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token): bool => ! $token->isIgnorable()));
        $namespace = '';
        $classes = [];

        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;

            if ($token->is(T_NAMESPACE) && $next?->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = "{$next->text}\\";
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next?->is(T_STRING)) {
                $classes[] = $namespace.$next->text;
            }
        }

        return $classes;
    }
}
