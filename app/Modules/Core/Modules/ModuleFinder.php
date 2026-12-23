<?php

declare(strict_types=1);

namespace App\Modules\Core\Modules;

use Illuminate\Console\Command;
use PhpToken;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/** Setiap folder langsung di bawah $path adalah satu modul. Dipakai ModuleServiceProvider. */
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

        foreach ($this->files('#^[^/]+/Console/.+\.php$#') as $path => $file) {
            $class = $this->namespace.'\\'.strtr(substr($file->getRelativePathname(), 0, -strlen('.php')), '/', '\\');
            $this->load($path, $class);

            if (is_subclass_of($class, Command::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $commands[] = $class;
            }
        }

        return $commands;
    }

    /** @return list<string> */
    public function scheduleFiles(): array
    {
        return array_keys(iterator_to_array($this->files('#^[^/]+/Routes/console\.php$#')));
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
