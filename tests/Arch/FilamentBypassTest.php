<?php

use Tests\Arch\Support\SourceScanner;

// Nilai bawaan Filament yang aman. Nilai lain membuat halaman melewati policy walaupun mode ketat
// aktif, atau membuat resource tidak ditemukan panel sehingga lolos dari pemeriksaan policy.
const FILAMENT_SAFE_VALUES = ['shouldSkipAuthorization' => 'false', 'isDiscovered' => 'true'];

/** @return list<array{int, string}> */
function filamentBypasses(string $code): array
{
    return [
        ...SourceScanner::calls($code, [], ['skipauthorization']),
        ...SourceScanner::staticPropertyWrites($code, array_keys(FILAMENT_SAFE_VALUES), FILAMENT_SAFE_VALUES),
    ];
}

test('app/ tidak melewati policy atau penemuan Filament', function () {
    $files = SourceScanner::phpFiles('app');

    expect($files)->not->toBeEmpty()
        ->and(SourceScanner::scan($files, filamentBypasses(...)))->toBe([]);
});

test('pelewat policy dan penemuan ditolak', function (string $code, string $name) {
    expect(array_column(filamentBypasses('<?php namespace App; '.$code), 1))->toBe([$name]);
})->with([
    ['UserResource::skipAuthorization();', 'skipauthorization'],
    ['$page->skipAuthorization(false);', 'skipauthorization'],
    ['$page?->SkipAuthorization();', 'skipauthorization'],
    ['$f = static::skipAuthorization(...);', 'skipauthorization'],
    ['class A { protected static bool $shouldSkipAuthorization = true; }', '$shouldSkipAuthorization'],
    ['class A { protected static bool $isDiscovered = false; }', '$isDiscovered'],
    ['class A { protected static bool $isDiscovered; }', '$isDiscovered'],
    ['class A { protected static bool $shouldSkipAuthorization = !false; }', '$shouldSkipAuthorization'],
    ['static::$shouldSkipAuthorization = $x;', '$shouldSkipAuthorization'],
    ['static::$shouldSkipAuthorization = !false;', '$shouldSkipAuthorization'],
    ['static::$isDiscovered = false;', '$isDiscovered'],
    ['static::$shouldSkipAuthorization |= true;', '$shouldSkipAuthorization'],
    ['static::$shouldSkipAuthorization |= false;', '$shouldSkipAuthorization'],
    ['$x = &static::$isDiscovered;', '$isDiscovered'],
    ['static::$isDiscovered = &$x;', '$isDiscovered'],
    ['[static::$shouldSkipAuthorization] = [false];', '$shouldSkipAuthorization'],
    ['[static::$isDiscovered] = true;', '$isDiscovered'],
]);

test('nilai aman, pembacaan, komentar, dan nama mirip diizinkan', function (string $code) {
    expect(filamentBypasses('<?php namespace App; '.$code))->toBe([]);
})->with([
    ['class A { protected static bool $shouldSkipAuthorization = false; protected static bool $isDiscovered = true; }'],
    ['static::$shouldSkipAuthorization = false; A::$isDiscovered = TRUE; self::$isDiscovered = \true;'],
    ['$x = static::$shouldSkipAuthorization || !A::$isDiscovered;'],
    ['// A::skipAuthorization(); static::$isDiscovered = false;'],
    ['$a->skipAuthorizationCheck(); static::$isDiscoveredAt = 1;'],
]);
