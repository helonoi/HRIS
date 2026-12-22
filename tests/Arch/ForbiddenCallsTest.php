<?php

use Tests\Arch\Support\SourceScanner;

const DEBUG_FUNCTIONS = ['dd', 'dump', 'var_dump', 'print_r', 'ray', 'die', 'exit'];

// Method Laravel yang sama fungsinya, misalnya $query->dd() atau collect()->dump().
const DEBUG_METHODS = ['dd', 'dump', 'ray', 'ddrawsql', 'dumprawsql'];

// Sama dengan isi preset security di vendor/pestphp/pest/src/ArchPresets/Security.php.
const INSECURE_FUNCTIONS = [
    'md5', 'sha1', 'uniqid', 'rand', 'mt_rand', 'tempnam', 'str_shuffle', 'shuffle', 'array_rand',
    'eval', 'exec', 'shell_exec', 'system', 'passthru', 'create_function', 'unserialize',
    'extract', 'mb_parse_str', 'dl', 'assert',
];

// Semua folder berisi kode PHP kecuali config/ (dan tests/).
const NON_CONFIG_DIRECTORIES = ['app', 'bootstrap', 'database', 'public', 'routes'];

/** @return list<string> */
function violationsIn(array $directories, array $functions, array $methods = []): array
{
    $files = SourceScanner::phpFiles(...$directories);

    // Daftar kosong berarti jalurnya salah, bukan berarti kodenya bersih.
    expect($files)->not->toBeEmpty();

    return SourceScanner::scan($files, fn (string $code) => SourceScanner::calls($code, $functions, $methods));
}

test('app/ tidak memakai fungsi debug', function () {
    expect(violationsIn(['app'], DEBUG_FUNCTIONS, DEBUG_METHODS))->toBe([]);
});

test('app/ tidak memakai fungsi yang rawan keamanan', function () {
    expect(violationsIn(['app'], INSECURE_FUNCTIONS))->toBe([]);
});

// Lapis kedua: ikut bertambah bila Pest menambah isi preset-nya.
arch()->preset()->security();

test('env() hanya dipanggil di config/', function () {
    expect(violationsIn(NON_CONFIG_DIRECTORIES, ['env']))->toBe([]);
});

test('pemeriksa menangkap bentuk pemanggilan terlarang', function (string $code, string $name) {
    $found = SourceScanner::calls('<?php namespace App; '.$code, [...DEBUG_FUNCTIONS, ...INSECURE_FUNCTIONS, 'env'], DEBUG_METHODS);

    expect(array_column($found, 1))->toBe([$name]);
})->with([
    ['dd($a);', 'dd'],
    ['\Dump($a);', 'dump'],
    ['die;', 'die'],
    ['exit(1);', 'exit'],
    ['eval($a);', 'eval'],
    ['`ls`;', 'shell_exec'],
    ['ray($a);', 'ray'],
    ['create_function("", "");', 'create_function'],
    ['\env("A");', 'env'],
    ['use function env as baca; baca("A");', 'env'],
    ['md5(...);', 'md5'],
    ['$query->dd();', 'dd'],
]);

test('pemeriksa mengabaikan komentar, string, dan method bernama mirip', function () {
    $code = <<<'PHP'
        <?php
        // dd($a); env('A');
        $teks = 'die(); eval(1); md5(2)';
        class Contoh { public function env() { return $this->env() . Lain::exit() . $a->md5(); } }
        PHP;

    expect(SourceScanner::calls($code, [...DEBUG_FUNCTIONS, ...INSECURE_FUNCTIONS, 'env'], DEBUG_METHODS))->toBe([]);
});
