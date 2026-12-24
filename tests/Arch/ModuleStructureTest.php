<?php

use PhpParser\Node;
use PhpParser\NodeFinder;
use Tests\Arch\Support\SourceScanner;

// Folder di luar daftar tidak didaftarkan atau tidak diperiksa siapa pun. Folder baru ditambahkan di sini
// lewat issue untuk qa-tester, karena backend-dev tidak mengubah tests/Arch/.
const MODULE_FOLDERS = [
    'Actions', 'Casts', 'Console', 'Contracts', 'Enums', 'Events', 'Exceptions', 'Filament', 'Http', 'Jobs',
    'Listeners', 'Mail', 'Models', 'Notifications', 'Policies', 'Routes', 'Rules', 'Services', 'ValueObjects',
];

const MODULE_EXTRA_FOLDERS = ['Core' => ['Encryption', 'Files', 'Modules']];

/**
 * @param  list<string>  $folders  "app/Modules/<Modul>/<Folder>"
 * @return list<string>
 */
function unknownModuleFolders(array $folders): array
{
    $unknown = array_filter($folders, function (string $folder) {
        [, , $module, $name] = explode('/', $folder);

        return ! in_array($name, [...MODULE_FOLDERS, ...MODULE_EXTRA_FOLDERS[$module] ?? []], true);
    });

    return array_values(array_map(fn (string $folder) => "{$folder} folder tidak dikenal", $unknown));
}

/** @return list<array{int, string}> */
function misplacedClass(string $code, string $path): array
{
    // Hanya Routes/ langsung di bawah modul yang berisi file tanpa class.
    if (preg_match('#^app/Modules/[^/]+/Routes/#', $path) === 1) {
        return [];
    }

    $expected = 'App\\'.strtr(substr($path, strlen('app/'), -strlen('.php')), '/', '\\');
    $found = [];

    foreach ((new NodeFinder)->findInstanceOf(SourceScanner::parse($code), Node\Stmt\ClassLike::class) as $class) {
        if ($class->name !== null) {
            $found[$class->namespacedName->toString()] = $class->name->getStartLine();
        }
    }

    return isset($found[$expected]) ? [] : [[
        array_values($found)[0] ?? 1,
        "harus berisi {$expected}, isinya ".(implode(', ', array_keys($found)) ?: 'tanpa class'),
    ]];
}

/** @return list<array{int, string}> */
function moduleMigration(string $code, string $path): array
{
    if (preg_match('#/migrations/#i', $path) === 1) {
        return [[1, 'ada di folder migrations; pindahkan ke database/migrations/']];
    }

    $classes = (new NodeFinder)->find(SourceScanner::parse($code), fn (Node $node) => $node instanceof Node\Stmt\Class_
        && strcasecmp((string) $node->extends?->toString(), 'Illuminate\Database\Migrations\Migration') === 0);

    return array_map(fn (Node $class) => [$class->getStartLine(), 'class migrasi; pindahkan ke database/migrations/'], $classes);
}

/** @return list<array{int, string}> */
function namedModules(string $code): array
{
    $statements = SourceScanner::parse($code);
    $finder = new NodeFinder;
    $references = [];

    foreach ($finder->find($statements, fn (Node $node) => $node instanceof Node\Stmt\Use_ || $node instanceof Node\Stmt\GroupUse) as $use) {
        foreach ($use->uses as $item) {
            $prefix = $use instanceof Node\Stmt\GroupUse ? $use->prefix.'\\' : '';
            $references[] = [$item->getStartLine(), $prefix.$item->name];
        }
    }

    // Nama lengkap (alias sudah diurai), string, dan potongan string berinterpolasi.
    foreach ($finder->find($statements, fn (Node $node) => $node instanceof Node\Name\FullyQualified
        || $node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) as $node) {
        $references[] = [$node->getStartLine(), $node instanceof Node\Name ? $node->toString() : $node->value];
    }

    $found = [];

    foreach ($references as [$line, $text]) {
        // Sisa jalur ikut ditelan, supaya Core\Modules\ModuleFinder tidak terbaca sebagai modul lain.
        preg_match_all('#\bModules[\\\\/]+(\w+)[\w\\\\/]*#i', $text, $matches);

        foreach (array_diff($matches[1], ['Core']) as $module) {
            $found[] = [$line, "menyebut modul {$module}"];
        }
    }

    return $found;
}

test('folder di dalam modul ada di daftar yang dikenal', function () {
    $folders = array_map(SourceScanner::relative(...), glob(dirname(__DIR__, 2).'/app/Modules/*/{,.}[!.]*', GLOB_BRACE | GLOB_ONLYDIR));

    expect($folders)->not->toBeEmpty()
        ->and(unknownModuleFolders($folders))->toBe([]);
});

test('class di modul sesuai letaknya', function () {
    $files = SourceScanner::phpFiles('app/Modules');

    expect($files)->not->toBeEmpty()
        ->and(SourceScanner::scan($files, fn (string $code, string $file) => misplacedClass($code, SourceScanner::relative($file))))->toBe([]);
});

test('tidak ada migrasi di app/Modules', function () {
    // Semua jenis file, bukan hanya .php: isi folder migrations apa pun ditolak.
    $files = array_keys(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        dirname(__DIR__, 2).'/app/Modules', FilesystemIterator::SKIP_DOTS,
    ))));

    expect($files)->not->toBeEmpty()
        ->and(SourceScanner::scan($files, fn (string $code, string $file) => moduleMigration($code, SourceScanner::relative($file))))->toBe([]);
});

test('file pendaftaran bersama tidak menyebut modul selain Core', function () {
    $directories = ['bootstrap', 'app/Providers', 'routes'];

    expect(array_filter($directories, fn (string $directory) => SourceScanner::phpFiles($directory) === []))->toBe([])
        ->and(SourceScanner::scan(SourceScanner::phpFiles(...$directories), namedModules(...)))->toBe([]);
});

test('pemeriksa folder membedakan yang dikenal dan yang tidak', function () {
    $known = array_map(fn (string $name) => "app/Modules/Leave/{$name}", MODULE_FOLDERS);
    $core = ['app/Modules/Core/Encryption', 'app/Modules/Core/Files', 'app/Modules/Core/Modules'];
    $unknown = ['app/Modules/Leave/listeners', 'app/Modules/Leave/Command', 'app/Modules/Core/Migrations',
        'app/Modules/Leave/Encryption', 'app/Modules/CoreExtra/Files', 'app/Modules/Leave/.draf'];

    expect(unknownModuleFolders([...$known, ...$core, ...$unknown]))
        ->toBe(array_map(fn (string $folder) => "{$folder} folder tidak dikenal", $unknown));
});

test('class yang tidak sesuai letaknya ditolak', function (string $path, string $code, int $line) {
    expect(array_column(misplacedClass("<?php\n".$code, "app/Modules/Leave/{$path}.php"), 0))->toBe([$line]);
})->with([
    ['Services/A', 'return [];', 1],
    ['Services/A', "namespace App\Modules\Leave\Services;\nclass B {}", 3],
    ['Services/A', 'namespace App\Services; class A {}', 2],
    'beda huruf' => ['Services/A', 'namespace App\Modules\Leave\services; class A {}', 2],
    ['Services/A', 'namespace App\Modules\Leave\Services; new class {};', 1],
    'routes huruf kecil' => ['routes/web', 'return [];', 1],
    'Routes bertingkat' => ['Console/Routes/A', 'return [];', 1],
]);

test('class sesuai letak dan file route diizinkan', function (string $path, string $code) {
    expect(misplacedClass('<?php namespace App\Modules\Leave\Services; '.$code, "app/Modules/Leave/{$path}.php"))->toBe([]);
})->with([
    ['Services/A', 'final class A {}'],
    ['Services/A', 'class B {} interface A {}'],
    ['Services/A', 'trait A {}'],
    ['Services/A', 'enum A {}'],
    ['Routes/console', 'return;'],
]);

test('migrasi di modul ditolak', function (string $path, string $code) {
    expect(moduleMigration('<?php '.$code, "app/Modules/Leave/{$path}"))->not->toBeEmpty();
})->with([
    ['Migrations/a.php', ''],
    ['Services/MIGRATIONS/lama/a.sql', ''],
    ['Services/A.php', 'class A extends \Illuminate\Database\Migrations\Migration {}'],
    ['Services/A.php', 'use Illuminate\Database\Migrations\Migration as M; return new class extends M {};'],
    ['Services/A.php', 'class A extends \illuminate\database\migrations\migration {}'],
]);

test('file modul yang bukan migrasi diizinkan', function () {
    $code = '<?php use App\Migration; // extends \Illuminate\Database\Migrations\Migration
        class A extends Migration {}';

    expect(moduleMigration($code, 'app/Modules/Leave/Services/MigrationsReport.php'))->toBe([]);
});

test('penyebutan modul selain Core ditolak', function (string $code) {
    expect(namedModules('<?php namespace App\Providers; '.$code))->not->toBeEmpty();
})->with([
    ['use App\Modules\Payroll\Services\A;'],
    ['use App\Modules\{Core\Services\A, Payroll\Services\B};'],
    ['new \App\Modules\Payroll\Services\A;'],
    ['use App\Modules as M; M\Payroll\A::run();'],
    ['use App\Modules\Payroll as P;'],
    ['use App\Modules\CoreExtra\A;'],
    ['$x = "App\\\\Modules\\\\Payroll\\\\A";'],
    ['$x = "App\\\\Modules\\\\Payroll\\\\{$a}";'],
    ['$x = app_path("Modules/Payroll");'],
    ['$x = __DIR__."/../app/modules/Payroll/Routes/web.php";'],
]);

test('Core, akar modul, dan komentar diizinkan', function () {
    $code = <<<'PHP'
        <?php
        // App\Modules\Payroll, app_path('Modules/Payroll')
        use App\Modules;
        use App\Modules\Core\Modules\ModuleFinder;
        $a = ['App\Modules', 'App\Modules\Core\Services', app_path('Modules'), app_path('Modules/Core'), "App\Modules\\$x"];
        PHP;

    expect(namedModules($code))->toBe([]);
});
