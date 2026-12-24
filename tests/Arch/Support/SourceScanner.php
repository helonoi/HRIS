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

    public static function relative(string $path): string
    {
        return str_replace(dirname(__DIR__, 3).'/', '', $path);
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
                $violations[] = self::relative($file).":{$line} {$name}";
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

    /**
     * Penulisan ke properti static yang namanya ada di $properties (peka huruf besar-kecil), lewat
     * class, static, self, atau object, dan deklarasi ulangnya di class lain. Membaca tidak dihitung.
     *
     * @param  list<string>  $properties  nama tanpa $
     * @param  array<string, 'true'|'false'>  $safe  literal yang boleh dideklarasikan atau ditulis dengan `=`
     * @return list<array{int, string}>
     */
    public static function staticPropertyWrites(string $code, array $properties, array $safe = []): array
    {
        $found = [];
        $isSafe = fn (string $name, ?Node\Expr $value) => $value instanceof Node\Expr\ConstFetch
            && $value->name->toLowerString() === ($safe[$name] ?? null);

        foreach ((new NodeFinder)->find(self::parse($code), fn (Node $node) => true) as $node) {
            if ($node instanceof Node\Stmt\Property && $node->isStatic()) {
                foreach ($node->props as $property) {
                    if (in_array($property->name->toString(), $properties, true)
                        && ! $isSafe($property->name->toString(), $property->default)) {
                        $found[] = [$property->getStartLine(), '$'.$property->name];
                    }
                }
            }

            $targets = match (true) {
                $node instanceof Node\Expr\Assign, $node instanceof Node\Expr\AssignOp,
                $node instanceof Node\Expr\PreInc, $node instanceof Node\Expr\PostInc,
                $node instanceof Node\Expr\PreDec, $node instanceof Node\Expr\PostDec => [$node->var],
                // Referensi di kanan juga, karena nilainya bisa diubah lewat variabel di kiri.
                $node instanceof Node\Expr\AssignRef => [$node->var, $node->expr],
                $node instanceof Node\Stmt\Foreach_ => [$node->keyVar, $node->valueVar],
                $node instanceof Node\ArrayItem && $node->byRef => [$node->value],
                default => [],
            };

            // Destructuring ([X::$a, X::$b] = ...) bisa bersarang.
            while ($targets !== []) {
                $target = array_shift($targets);

                if ($target instanceof Node\Expr\List_) {
                    foreach ($target->items as $item) {
                        // Item ber-& sudah diperiksa sebagai ArrayItem di atas.
                        if ($item !== null && ! $item->byRef) {
                            $targets[] = $item->value;
                        }
                    }
                } elseif ($target instanceof Node\Expr\StaticPropertyFetch
                    && $target->name instanceof Node\VarLikeIdentifier
                    && in_array($target->name->toString(), $properties, true)
                    && ! ($node instanceof Node\Expr\Assign && $target === $node->var && $isSafe($target->name->toString(), $node->expr))) {
                    $found[] = [$target->getStartLine(), '$'.$target->name];
                }
            }
        }

        return $found;
    }
}
