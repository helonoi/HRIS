<?php

use PhpParser\Node;
use PhpParser\NodeFinder;
use Tests\Arch\Support\SourceScanner;

/**
 * OpenSpout\Reader membaca file XLSX, ODS, dan CSV dari luar. Versi sebelum 4.33.1 bisa menghabiskan memori saat
 * membaca file rekayasa (GHSA-84qc-g7hh-cwgg). Aplikasi ini hanya butuh penulisnya, untuk ekspor.
 *
 * @return list<array{int, string}>
 */
function openSpoutReaders(string $code): array
{
    $found = [];

    foreach ((new NodeFinder)->find(SourceScanner::parse($code), fn (Node $node) => true) as $node) {
        $names = match (true) {
            // Hanya awalannya yang ditulis lengkap di `use` berkelompok.
            $node instanceof Node\Stmt\GroupUse => array_map(fn (Node\UseItem $use) => "{$node->prefix}\\{$use->name}", $node->uses),
            $node instanceof Node\Name => [$node->toString()],
            // Nama class di dalam teks, misalnya app('OpenSpout\Reader\XLSX\Reader').
            $node instanceof Node\Scalar\String_ => [$node->value],
            default => [],
        };

        foreach (preg_grep('#^\\\\?OpenSpout\\\\+Reader(\\\\|$)#i', $names) as $name) {
            $found[] = [$node->getStartLine(), $name];
        }
    }

    return $found;
}

test('app/ tidak memakai OpenSpout\Reader', function () {
    $files = SourceScanner::phpFiles('app');

    expect($files)->not->toBeEmpty()
        ->and(SourceScanner::scan($files, openSpoutReaders(...)))->toBe([]);
});

test('pemakaian OpenSpout\Reader ditangkap', function (string $code) {
    expect(openSpoutReaders('<?php namespace App; '.$code))->not->toBeEmpty();
})->with([
    'use' => ['use OpenSpout\Reader\XLSX\Reader;'],
    'use dengan alias' => ['use OpenSpout\Reader\ODS\Reader as Pembaca;'],
    'use namespace' => ['use OpenSpout\Reader; new Reader\CSV\Reader;'],
    'use berkelompok' => ['use OpenSpout\{Reader\XLSX\Reader, Writer\XLSX\Writer};'],
    'use berkelompok dari Reader' => ['use OpenSpout\Reader\{CSV\Reader, XLSX\Options};'],
    'nama lengkap' => ['new \OpenSpout\Reader\XLSX\Reader;'],
    'alias namespace' => ['use OpenSpout as O; new O\Reader\XLSX\Reader;'],
    'tipe parameter' => ['class A { public function b(\OpenSpout\Reader\ReaderInterface $c): void {} }'],
    'huruf kecil' => ['new \openspout\reader\xlsx\reader;'],
    'teks' => ['app("OpenSpout\\\\Reader\\\\XLSX\\\\Reader");'],
]);

test('penulis, komentar, dan nama mirip diizinkan', function (string $code) {
    expect(openSpoutReaders('<?php namespace App; '.$code))->toBe([]);
})->with([
    ['use OpenSpout\Writer\XLSX\Writer; use OpenSpout\Common\Entity\Row; new Writer;'],
    ['use OpenSpout\{Writer\XLSX\Writer, Common\Entity\Row};'],
    ['// new \OpenSpout\Reader\XLSX\Reader;'],
    ['use App\Reader\Reader; new \OpenSpout\ReaderLain; $x = "Jangan memakai OpenSpout\Reader";'],
]);
