<?php

use Tests\Arch\Support\SourceScanner;

// Saklar owen-it/laravel-auditing. Sekali dimatikan, data tetap tersimpan tanpa baris di `audits`,
// dan di queue worker tetap mati untuk job berikutnya. Tidak ada pengecualian: bila suatu saat
// dibutuhkan, usulkan lewat issue tersendiri.
const AUDIT_OFF_METHODS = ['disableauditing', 'withoutauditing'];

const AUDIT_OFF_PROPERTIES = ['auditingDisabled', 'auditingGloballyDisabled'];

/** @return list<array{int, string}> */
function auditSwitches(string $code): array
{
    return [
        ...SourceScanner::calls($code, [], AUDIT_OFF_METHODS),
        ...SourceScanner::staticPropertyWrites($code, AUDIT_OFF_PROPERTIES),
    ];
}

test('app/, database/, dan routes/ tidak mematikan riwayat audit', function () {
    $violations = [];

    foreach (['app', 'database', 'routes'] as $directory) {
        $files = SourceScanner::phpFiles($directory);

        // Daftar kosong berarti jalurnya salah, bukan berarti kodenya bersih.
        expect($files)->not->toBeEmpty();

        $violations = [...$violations, ...SourceScanner::scan($files, auditSwitches(...))];
    }

    expect($violations)->toBe([]);
});

test('pemeriksa menangkap cara mematikan audit', function (string $code, array $names) {
    expect(array_column(auditSwitches('<?php namespace App; '.$code), 1))->toBe($names);
})->with([
    ['User::disableAuditing();', ['disableauditing']],
    ['static::disableAuditing();', ['disableauditing']],
    ['self::withoutAuditing($f);', ['withoutauditing']],
    ['$user->disableAuditing();', ['disableauditing']],
    ['$user?->withoutAuditing($f);', ['withoutauditing']],
    ['$user::WithoutAuditing($f);', ['withoutauditing']],
    ['$f = User::disableAuditing(...);', ['disableauditing']],
    ['User::$auditingDisabled = true;', ['$auditingDisabled']],
    ['\OwenIt\Auditing\Models\Audit::$auditingGloballyDisabled = true;', ['$auditingGloballyDisabled']],
    ['static::$auditingDisabled = $mati;', ['$auditingDisabled']],
    ['self::$auditingDisabled |= true;', ['$auditingDisabled']],
    ['$user::$auditingDisabled ??= true;', ['$auditingDisabled']],
    ['User::$auditingDisabled++;', ['$auditingDisabled']],
    ['++User::$auditingDisabled;', ['$auditingDisabled']],
    ['User::$auditingDisabled--;', ['$auditingDisabled']],
    ['--User::$auditingDisabled;', ['$auditingDisabled']],
    ['User::$auditingDisabled = &$mati;', ['$auditingDisabled']],
    ['$mati = &User::$auditingDisabled;', ['$auditingDisabled']],
    ['$a = [&User::$auditingDisabled];', ['$auditingDisabled']],
    ['[&User::$auditingDisabled] = $a;', ['$auditingDisabled']],
    ['[User::$auditingDisabled, [Audit::$auditingGloballyDisabled]] = $a;', ['$auditingDisabled', '$auditingGloballyDisabled']],
    ['list(1 => User::$auditingDisabled) = $a;', ['$auditingDisabled']],
    ['foreach ($a as User::$auditingDisabled) {}', ['$auditingDisabled']],
    ['foreach ($a as User::$auditingDisabled => $v) {}', ['$auditingDisabled']],
    ['class A extends User { public static $auditingDisabled = true; }', ['$auditingDisabled']],
    ['class A extends Audit { public static bool $auditingGloballyDisabled = true; }', ['$auditingGloballyDisabled']],
]);

test('pemeriksa audit menyebut baris pelanggaran', function () {
    $code = "<?php\n\nUser::disableAuditing();\n\nUser::\$auditingDisabled = true;\n";

    expect(auditSwitches($code))->toBe([[3, 'disableauditing'], [5, '$auditingDisabled']]);
});

test('pemeriksa audit mengabaikan komentar, teks, pembacaan, dan nama mirip', function () {
    $code = <<<'PHP'
        <?php
        // User::disableAuditing(); User::$auditingDisabled = true;
        /** withoutAuditing() */
        $teks = 'disableAuditing(); $auditingDisabled = true';
        class Contoh
        {
            private bool $auditingDisabled = false;

            public static $AuditingDisabled;

            public function cek($user)
            {
                static::isAuditingDisabled();
                $user->enableAuditing();
                $mati = User::$auditingDisabled || Audit::$auditingGloballyDisabled;
                [$a[User::$auditingDisabled]] = [User::$auditingDisabled];
                foreach ([Audit::$auditingGloballyDisabled] as $nilai) {}
                User::$auditingDisabledAt = $mati;
                $this->auditingDisabled = true;
            }
        }
        PHP;

    expect(auditSwitches($code))->toBe([]);
});
