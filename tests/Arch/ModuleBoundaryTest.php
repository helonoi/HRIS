<?php

use PhpParser\Node;
use PhpParser\NodeFinder;
use Tests\Arch\Support\SourceScanner;

/*
 * Batas antar-modul. Dari App\Modules\<A>, isi App\Modules\<B> hanya boleh dipakai bila publik:
 *   - App\Modules\<B>\Contracts\...  interface dan DTO layanan publik modul B
 *   - App\Modules\<B>\Events\...     event modul B
 *   - App\Modules\<B>\Models\{Employee,User,LegalEntity,Branch,File}  tabel jangkar
 * Selebihnya (Models, Services, Actions, dan lain-lain) dianggap internal.
 */

/** @return list<array{int, string}> */
function boundaryViolations(string $code, string $module): array
{
    $statements = SourceScanner::parse($code);
    $finder = new NodeFinder;
    $references = [];

    foreach ($finder->findInstanceOf($statements, Node\Stmt\Use_::class) as $use) {
        foreach ($use->uses as $item) {
            $references[] = [$item->getStartLine(), $item->name->toString()];
        }
    }

    foreach ($finder->findInstanceOf($statements, Node\Stmt\GroupUse::class) as $group) {
        foreach ($group->uses as $item) {
            $references[] = [$item->getStartLine(), $group->prefix->toString().'\\'.$item->name->toString()];
        }
    }

    // Nama lengkap tanpa `use`, dan nama class yang ditulis sebagai string (misalnya relasi).
    foreach ($finder->findInstanceOf($statements, Node\Name\FullyQualified::class) as $name) {
        $references[] = [$name->getStartLine(), $name->toString()];
    }

    foreach ($finder->findInstanceOf($statements, Node\Scalar\String_::class) as $string) {
        $references[] = [$string->getStartLine(), ltrim($string->value, '\\')];
    }

    $public = '/^(Contracts|Events)\\\\|^Models\\\\(Employee|User|LegalEntity|Branch|File)$/';

    return array_values(array_filter($references, fn (array $reference) => preg_match('/^App\\\\Modules\\\\(\w+)\\\\(.+)$/', $reference[1], $match) === 1
        && $match[1] !== $module
        && preg_match($public, $match[2]) !== 1));
}

// Berlaku otomatis untuk setiap folder di app/Modules; lulus selama belum ada modul.
test('modul hanya memakai bagian publik modul lain', function () {
    $violations = SourceScanner::scan(
        SourceScanner::phpFiles('app/Modules'),
        fn (string $code, string $file) => boundaryViolations($code, explode('/', explode('/app/Modules/', $file)[1])[0]),
    );

    expect($violations)->toBe([]);
});

test('bagian internal modul lain ditolak', function (string $code) {
    expect(boundaryViolations('<?php namespace App\Modules\Payroll; '.$code, 'Payroll'))->not->toBeEmpty();
})->with([
    'use model' => ['use App\Modules\Leave\Models\LeaveRequest;'],
    'use service' => ['use App\Modules\Leave\Services\LeaveBalance;'],
    'group use' => ['use App\Modules\Leave\{Events\LeaveApproved, Models\LeaveRequest};'],
    'nama lengkap' => ['new \App\Modules\Leave\Actions\ApproveLeave;'],
    'alias namespace' => ['use App\Modules\Leave as Cuti; Cuti\Models\LeaveRequest::query();'],
    'string' => ['$x = "App\\\\Modules\\\\Leave\\\\Models\\\\LeaveRequest";'],
    'modul bernama Contracts' => ['use App\Modules\Contracts\Models\Contract;'],
    'mirip model jangkar' => ['use App\Modules\Organization\Models\EmployeeNote;'],
]);

test('bagian publik modul lain dan modul sendiri diizinkan', function (string $code) {
    expect(boundaryViolations('<?php namespace App\Modules\Payroll; '.$code, 'Payroll'))->toBeEmpty();
})->with([
    'layanan publik' => ['use App\Modules\Leave\Contracts\LeaveBalances;'],
    'event' => ['use App\Modules\Leave\Events\LeaveApproved;'],
    'model jangkar' => ['use App\Modules\Organization\Models\{Employee, LegalEntity, Branch}; use App\Modules\Core\Models\{User, File};'],
    'jangkar di App\Models' => ['use App\Models\User;'],
    'modul sendiri' => ['use App\Modules\Payroll\Models\PayrollRun;'],
    'komentar' => ['// use App\Modules\Leave\Models\LeaveRequest;'],
]);
