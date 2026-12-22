<?php

namespace Tests\Arch\Support;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Membaca kode sebagai pohon sintaks (nikic/php-parser, bawaan pest-plugin-arch), tanpa
 * menjalankannya. Komentar dan isi string tidak tertukar dengan pemanggilan sungguhan.
 *
 * Arch plugin Pest tidak dipakai sendirian karena melewatkan file tanpa class (misalnya helper
 * atau route), fungsi yang tidak terpasang (ray, create_function), dan operator backtick.
 */
final class SourceScanner
{
    /** @return list<string> */
    public static function phpFiles(string ...$directories): array
    {
        $files = [];

        foreach ($directories as $directory) {
            $path = dirname(__DIR__, 3).'/'.$directory;

            if (! is_dir($path)) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)) as $file) {
                // bootstrap/cache berisi file buatan Laravel, bukan kode kita.
                if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/bootstrap/cache/')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /** @return array<Node> */
    public static function parse(string $code): array
    {
        $statements = (new ParserFactory)->createForHostVersion()->parse($code) ?? [];

        // NameResolver mengubah alias dan nama relatif menjadi nama lengkap.
        return (new NodeTraverser(new NameResolver))->traverse($statements);
    }

    /**
     * Menjalankan pemeriksa pada banyak file dan menandai temuan dengan "file:baris nama".
     *
     * @param  list<string>  $files
     * @param  callable(string $code, string $file): list<array{int, string}>  $check
     * @return list<string>
     */
    public static function scan(array $files, callable $check): array
    {
        $violations = [];

        foreach ($files as $file) {
            foreach ($check((string) file_get_contents($file), $file) as [$line, $name]) {
                $violations[] = str_replace(dirname(__DIR__, 3).'/', '', $file).":{$line} {$name}";
            }
        }

        return $violations;
    }

    /**
     * Pemanggilan fungsi global, termasuk `\nama()`, alias `use function`, die, exit, eval, dan
     * backtick (sama dengan shell_exec). Method hanya diperiksa bila namanya ada di $methods.
     *
     * @param  list<string>  $functions
     * @param  list<string>  $methods
     * @return list<array{int, string}>
     */
    public static function calls(string $code, array $functions, array $methods = []): array
    {
        $found = [];

        foreach ((new NodeFinder)->find(self::parse($code), fn (Node $node) => true) as $node) {
            [$name, $list] = match (true) {
                $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name => [$node->name->toLowerString(), $functions],
                $node instanceof Node\Expr\Exit_ => [$node->getAttribute('kind') === Node\Expr\Exit_::KIND_DIE ? 'die' : 'exit', $functions],
                $node instanceof Node\Expr\Eval_ => ['eval', $functions],
                $node instanceof Node\Expr\ShellExec => ['shell_exec', $functions],
                ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
                    && $node->name instanceof Node\Identifier => [$node->name->toLowerString(), $methods],
                default => [null, []],
            };

            if (in_array($name, $list, true)) {
                $found[] = [$node->getStartLine(), $name];
            }
        }

        return $found;
    }
}
