<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use App\Modules\Core\Casts\EncryptedColumn;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * Menemukan semua model dengan kolom terenkripsi di app/, di folder mana pun letaknya, supaya tabel baru
 * tidak terlewat saat kunci diganti. Internal modul Core.
 */
final readonly class EncryptedModels
{
    /** Tanpa isian berarti seluruh app/. */
    public function __construct(private ?string $path = null, private string $namespace = 'App') {}

    /**
     * Satu isian per tabel. Model kedua di tabel yang sama hanya membawa kolom yang belum disebut.
     *
     * @return non-empty-list<array{Model, non-empty-list<string>}>
     *
     * @throws LogicException Ada file yang tidak bisa dimuat, atau tidak ada kolom terenkripsi sama sekali.
     */
    public function all(): array
    {
        $found = $seen = [];

        // Hanya nama berhuruf besar, karena Routes/console.php berjalan begitu dimuat.
        foreach (Finder::create()->files()->in($this->path ?? app_path())->name('/^[A-Z]\w*\.php$/')->sortByName() as $file) {
            $class = $this->namespace.'\\'.strtr(substr($file->getRelativePathname(), 0, -strlen('.php')), '/', '\\');

            if (! class_exists($class) && ! interface_exists($class, false) && ! trait_exists($class, false)) {
                throw new LogicException("Class {$class} tidak bisa dimuat, jadi tidak pasti semua kolom terenkripsi ditemukan.");
            }

            if (! is_subclass_of($class, Model::class) || new ReflectionClass($class)->isAbstract()) {
                continue;
            }

            $model = new $class;
            $table = $model->getTable();
            $columns = array_values(array_diff(EncryptedColumn::columnsIn($model->getCasts()), $seen[$table] ?? []));

            if ($columns !== []) {
                $seen[$table] = [...$seen[$table] ?? [], ...$columns];
                $found[] = [$model, $columns];
            }
        }

        return $found === [] ? throw new LogicException('Tidak ada model dengan kolom terenkripsi yang ditemukan.') : $found;
    }
}
