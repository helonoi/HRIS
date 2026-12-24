<?php

use Illuminate\Console\Attributes\Aliases;
use Illuminate\Console\Attributes\Signature;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Tests\Arch\Support\SourceScanner;

/** @return list<string> kata pertama tiap teks, dipecah pada `|` */
function commandWords(array $texts): array
{
    $words = array_map(fn (?string $text) => explode('|', preg_split('/\s+/', trim((string) $text))[0]), array_values($texts));

    return array_values(array_filter(array_merge([], ...$words)));
}

/**
 * Urutan prioritas Laravel sengaja tidak ditiru: semua nama yang ditulis di class dihitung, juga yang
 * tertimpa, karena dua nama berbeda di satu class memang menyesatkan.
 *
 * @return list<string> kosong berarti namanya tidak terbaca
 */
function commandNames(Node\Stmt\Class_ $class): array
{
    $setInCode = '/\$this->(set(Name|Aliases)\(|(signature|name|aliases)(\[[^]]*\])? (\?\?|\.)?= )/';

    if (preg_match($setInCode, (new Standard)->prettyPrint([$class])) === 1) {
        return [];
    }

    $value = fn (?Node\Expr $expr) => $expr === null ? null : (new ConstExprEvaluator)->evaluateSilently($expr);
    $names = $aliases = [];

    try {
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                match ($item->name->toString()) {
                    'signature', 'name' => $names[] = $value($item->default),
                    'aliases' => $aliases = (array) $value($item->default),
                    default => null,
                };
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($class->attrGroups, Node\Attribute::class) as $attribute) {
            $type = $attribute->name->toString();

            if (in_array($type, [Signature::class, Aliases::class, AsCommand::class], true)) {
                $arguments = [];

                foreach ($attribute->args as $position => $arg) {
                    $arguments[$arg->name?->name ?? $position] = $value($arg->value);
                }

                // Objek atributnya yang memilah argumen; AsCommand menggabung alias ke name dengan `|`.
                $made = new $type(...$arguments);
                $names[] = $made->signature ?? $made->name ?? null;
                $aliases = [...$aliases, ...$made->aliases ?? []];
            }
        }
    } catch (ConstExprEvaluationException) {
        return [];
    }

    return commandWords($names) === [] ? [] : commandWords([...$names, ...$aliases]);
}

/**
 * @param  array<string, string>  $sources  jalur => kode
 * @return list<string>
 */
function commandNameViolations(array $sources): array
{
    $finder = new NodeFinder;
    $parents = $classes = $commands = $places = $violations = [];

    foreach ($sources as $path => $code) {
        $statements = SourceScanner::parse($code);

        foreach ($finder->findInstanceOf($statements, Node\Stmt\Class_::class) as $class) {
            $parents[strtolower((string) $class->namespacedName)] = $class->extends?->toString();
            $classes[] = ["{$path}:{$class->getStartLine()}", $class];
        }

        foreach ($finder->findInstanceOf($statements, Node\Expr\StaticCall::class) as $call) {
            if ($call->class instanceof Node\Name && in_array($call->class->toString(), ['Artisan', 'Illuminate\Support\Facades\Artisan'], true)
                && $call->name instanceof Node\Identifier && $call->name->name === 'command' && ! $call->isFirstClassCallable()) {
                $first = $call->getArgs()[0]->value;
                $commands[] = ["{$path}:{$call->getStartLine()}", commandWords([$first instanceof Node\Scalar\String_ ? $first->value : null])];
            }
        }
    }

    foreach ($classes as [$at, $class]) {
        $parent = $class->extends?->toString();

        // Ditelusuri lewat peta, supaya class di app/ tidak perlu di-autoload.
        while ($parent !== null && array_key_exists(strtolower($parent), $parents)) {
            $parent = $parents[strtolower($parent)];
        }

        $asCommand = $finder->findFirst($class->attrGroups, fn (Node $node) => $node instanceof Node\Name && $node->toString() === AsCommand::class);

        if (! $class->isAbstract() && ($asCommand !== null || is_a((string) $parent, Command::class, true))) {
            $commands[] = [$at, commandNames($class)];
        }
    }

    foreach ($commands as [$at, $names]) {
        if ($names === []) {
            $violations[] = "{$at} nama perintah tidak terbaca";
        }

        foreach ($names as $name) {
            $places[$name][$at] = $at;
        }
    }

    foreach (array_filter($places, fn (array $list) => count($list) > 1) as $name => $list) {
        sort($list);
        $violations[] = array_shift($list)." nama perintah \"{$name}\" juga dipakai di ".implode(', ', $list);
    }

    return $violations;
}

test('nama perintah artisan tidak ada yang sama', function () {
    $sources = [];

    foreach (SourceScanner::phpFiles('app', 'routes') as $file) {
        $sources[SourceScanner::relative($file)] = (string) file_get_contents($file);
    }

    expect($sources)->toHaveKeys(['app/Modules/Core/Console/ImportRegulationParametersCommand.php', 'routes/console.php'])
        ->and(commandNameViolations($sources))->toBe([]);
});

// Awalan `use` yang sama untuk semua kode contoh.
$header = '<?php use Illuminate\Console\Command; use Illuminate\Console\Attributes\{Signature, Aliases}; use Symfony\Component\Console\Attribute\AsCommand; ';

test('nama perintah yang bentrok ditolak', function (string $code) use ($header) {
    $sources = ['a.php' => $header.'class A extends Command { protected $signature = "x:a {--f}"; }', 'b.php' => $header.$code];

    expect(commandNameViolations($sources))->toBe(['a.php:1 nama perintah "x:a" juga dipakai di b.php:1']);
})->with([
    ['class B extends Command { protected $signature = "x:a {id}"; }'],
    ['class B extends Command { protected $name = "x:a"; }'],
    ['#[Signature("x:b", ["x:a"])] class B extends Command {}'],
    ['#[AsCommand("x:a")] class B {}'],
    ['#[AsCommand("x:b", aliases: ["x:a"])] class B extends Command {}'],
    ['class B extends Command { protected $signature = "x:b|x:a"; }'],
    ['class B extends Command { protected $signature = "x:b"; protected $aliases = ["x:a"]; }'],
    ['#[Aliases(["x:a"])] class B extends Command { protected $signature = "x:b"; }'],
    ['Artisan::command("x:a {id}", fn () => 1);'],
]);

test('nama yang tidak terbaca dilaporkan', function (string $code) use ($header) {
    expect(commandNameViolations(['b.php' => $header.$code]))->toBe(['b.php:1 nama perintah tidak terbaca']);
})->with([
    'tanpa nama' => ['class B extends Command {}'],
    'konstanta' => ['class B extends Command { protected $signature = self::NAMA; }'],
    'warisan' => ['abstract class P extends Command { protected $signature = "x:a"; } class B extends P { protected $aliases = ["x:b"]; }'],
    ['class B extends Command { protected $name = "x:b"; function f() { $this->setName("x:a"); } }'],
    ['class B extends Command { protected $signature = "x:b"; function f() { $this->aliases = ["x:a"]; } }'],
    ['class B extends Command { protected $name = "x:b"; function f() { $this->setAliases(["x:a"]); } }'],
    ['class B extends Command { protected $name = "x:b"; function f() { $this->signature = "x:a"; } }'],
    ['class B extends Command { protected $name = "x:b"; function f() { $this->name ??= "x:a"; } }'],
    ['class B extends Command { protected $name = "x:b"; function f() { $this->aliases[] = "x:a"; } }'],
    ['use Illuminate\Support\Facades\Artisan; Artisan::command($nama, fn () => 1);'],
]);

test('nama berbeda, class abstrak, dan class biasa diizinkan', function () use ($header) {
    $code = <<<'PHP'
        abstract class P extends Command { protected $signature = 'x:a'; }
        class A extends P { protected $signature = 'x:b {x:a}'; }
        class B { protected $signature = 'x:a'; }
        class E extends Command { protected $signature = 'x:e'; protected $name = 'x:e'; }
        class C extends \App\Bus\ImportCommand {}
        class D extends Command { protected $signature = 'x:d'; function f($user) { $user->name = $this->name; } }
        Artisan::call('x:a');
        Artisan::command(...);
        Artisan::command(...);
        // Artisan::command('x:a', fn () => 1);
        Artisan::command('x:a', fn () => 1);
        PHP;

    expect(commandNameViolations(['a.php' => $header.$code]))->toBe([]);
});
