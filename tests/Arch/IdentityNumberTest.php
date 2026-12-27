<?php

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Tests\Arch\Support\SourceScanner;
use Tests\TestCase;

/*
 * Nomor identitas karyawan hanya dibaca modul Organization. Employee adalah model jangkar, jadi
 * ModuleBoundaryTest tidak bisa menjaganya.
 *
 * Tidak dijaga, karena tidak bisa dikenali dari teks kodenya: nama yang dirangkai ('ni'.'k',
 * ->{$kolom}), nilai yang dibaca tanpa menyebut kolom (getAttributes(), makeVisible(getHidden())),
 * potongan SQL berspasi yang disimpan di variabel sebelum dipakai, variabel $nik, dan file di luar app/.
 */

// Aplikasi dinyalakan supaya daftar kolomnya dibaca dari model yang sungguhan.
uses(TestCase::class);

// File => kolom yang boleh disebut, masing-masing dengan alasan. Bukan per folder.
const IDENTITY_EXCEPTIONS = [
    // Nilai case SensitiveValue::Nik, nama jenis nilai yang kebetulan sama dengan nama kolom.
    'app/Modules/Core/Contracts/SensitiveValue.php' => ['nik'],
];

/** @return list<string> kolom terenkripsi Employee dan blind index-nya */
function identityColumns(): array
{
    $columns = EncryptedColumn::columnsIn((new Employee)->getCasts());

    // Daftar kosong berarti cara membacanya salah, bukan berarti tidak ada yang perlu dijaga.
    expect($columns)->not->toBeEmpty();

    return [...$columns, ...array_map(EncryptedColumn::indexColumn(...), $columns)];
}

/** @return list<array{int, string}> */
function identityReads(string $code): array
{
    $statements = SourceScanner::parse($code);
    $finder = new NodeFinder;
    $columns = identityColumns();
    $studly = implode('|', array_map(Str::studly(...), $columns));
    $found = $rawSql = [];

    // Argumen whereRaw(), DB::raw(), DB::select(), dan sejenisnya pasti SQL.
    foreach ($finder->find($statements, fn (Node $node) => ($node instanceof Node\Expr\MethodCall
        || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
        && $node->name instanceof Node\Identifier
        && preg_match('/(?-i:Raw)$|^(raw|select|selectone|statement|unprepared)$/i', $node->name->name) === 1) as $call) {
        foreach ($finder->find($call->args, fn (Node $node) => true) as $argument) {
            $rawSql[spl_object_id($argument)] = true;
        }
    }

    foreach ($finder->find($statements, fn (Node $node) => true) as $node) {
        // ->nik, ?->nik, ::$nik, argumen bernama nik:, dan whereNik() beserta gabungannya.
        if ($node instanceof Node\Identifier) {
            if (in_array($node->name, $columns, true)) {
                $found[] = [$node->getStartLine(), $node->name];
            } elseif (preg_match("/^(?:or)?where(?:\\w*?(?:and|or))?({$studly})(?=and|or|$)/i", $node->name, $match) === 1) {
                $found[] = [$node->getStartLine(), $node->name];
            }

            continue;
        }

        $text = match (true) {
            $node instanceof Node\Scalar\String_ => $node->value,
            $node instanceof Node\Scalar\InterpolatedString => implode('', array_map(
                fn (Node $part) => $part instanceof Node\InterpolatedStringPart ? $part->value : '?',
                $node->parts,
            )),
            default => null,
        };

        if ($text === null) {
            continue;
        }

        $isSql = isset($rawSql[spl_object_id($node)]) || $node->getAttribute('docLabel') === 'SQL'
            || preg_match('/\bselect\b.+\bfrom\b|\binsert\s+into\b|\bupdate\s+\S+\s+set\b|\bdelete\s+from\b|\b(order|group)\s+by\b|\bwhere\s+[\w."]+\s*([=<>!]|is\b|in\s*\(|i?like\b)/is', $text) === 1;
        $heredoc = in_array($node->getAttribute('kind'), [Node\Scalar\String_::KIND_HEREDOC, Node\Scalar\String_::KIND_NOWDOC], true);

        foreach ($columns as $column) {
            $word = '/(?<![\w$])'.$column.'(?!\w)/'.($isSql ? 'i' : '');

            if (preg_match($word, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            // Teks biasa ("NIK wajib diisi") lolos. Yang ditolak: SQL, teks tanpa spasi ('employees.nik',
            // 'employee:id,nik'), dan daftar kolom ('id, nik', 'employees.nik as x', 'nik desc').
            $item = '\s*(?:"?\w+"?\.)*"?\w+"?(?:\s+(?:as\s+"?\w+"?|asc|desc))?\s*';

            if ($isSql || preg_match('/\s/', $text) !== 1 || preg_match('/^(?:[\w.]+:)?'.$item.'(?:,'.$item.')*$/i', $text) === 1) {
                $found[] = [$node->getStartLine() + (int) $heredoc + substr_count(substr($text, 0, $match[0][1]), "\n"), $column];
            }
        }
    }

    return $found;
}

/** @return list<string> */
function identityFiles(): array
{
    return array_values(array_filter(
        SourceScanner::phpFiles('app'),
        fn (string $file) => ! str_starts_with(SourceScanner::relative($file), 'app/Modules/Organization/'),
    ));
}

test('nomor identitas karyawan tidak disebut di luar modul Organization', function () {
    $files = identityFiles();

    expect($files)->not->toBeEmpty();

    $violations = SourceScanner::scan($files, fn (string $code, string $file) => array_values(array_filter(
        identityReads($code),
        fn (array $read) => ! in_array($read[1], IDENTITY_EXCEPTIONS[SourceScanner::relative($file)] ?? [], true),
    )));

    expect($violations)->toBe([], "Nomor identitas karyawan hanya boleh dibaca modul Organization:\n- ".implode("\n- ", $violations)
        ."\nMinta datanya lewat layanan di app/Modules/Organization/Contracts/ (bila belum ada, buat issue; aksesnya "
        .'dicatat di access_logs). Bila ini bukan kolom karyawan, minta qa-tester menambah pengecualian per file '
        .'beserta alasannya di IDENTITY_EXCEPTIONS.');
});

test('semua file app/ di luar modul Organization diperiksa', function () {
    $files = array_map(SourceScanner::relative(...), identityFiles());

    expect($files)->toContain('app/Models/User.php', 'app/Providers/AppServiceProvider.php', 'app/Modules/Core/Contracts/SensitiveValue.php')
        ->not->toContain('app/Modules/Organization/Models/Employee.php');
});

test('setiap pengecualian masih dibutuhkan', function () {
    foreach (IDENTITY_EXCEPTIONS as $file => $columns) {
        $path = base_path($file);
        $read = is_file($path) ? array_column(identityReads((string) file_get_contents($path)), 1) : [];

        expect(array_values(array_diff($columns, $read)))->toBe([], "Hapus pengecualian yang tidak dibutuhkan lagi di {$file}.");
    }
});

test('daftar kolom berasal dari model Employee, termasuk blind index', function () {
    expect(identityColumns())->toContain('nik', 'nik_index', 'passport_number', 'residence_permit_number_index')
        ->not->toContain('employee_number', 'nationality');
});

test('pembacaan nomor identitas tertangkap', function (string $code, string $name) {
    expect(array_column(identityReads('<?php namespace App; '.$code), 1))->toBe([$name]);
})->with([
    ['$e->nik;', 'nik'],
    ['$e?->nik;', 'nik'],
    ['$e->{\'nik\'};', 'nik'],
    ['$e->bpjs_health_number;', 'bpjs_health_number'],
    ['$e->bpjs_employment_number;', 'bpjs_employment_number'],
    ['$e->passport_number;', 'passport_number'],
    ['$e->residence_permit_number;', 'residence_permit_number'],
    ['$e[\'nik\'];', 'nik'],
    ['$q->pluck("nik");', 'nik'],
    ['$q->where(\'nik_index\', $x);', 'nik_index'],
    ['$e->passport_number_index;', 'passport_number_index'],
    ['Employee::query()->whereEncrypted(\'nik\', $x);', 'nik'],
    ['$q->select(\'employees.nik\');', 'nik'],
    ['$q->select(\'employees.nik as x\');', 'nik'],
    ['$q->select(\'nik as x\');', 'nik'],
    ['$q->select(\'id, nik\');', 'nik'],
    ['$q->orderBy(\'nik desc\');', 'nik'],
    ['data_get($x, \'employee.nik\');', 'nik'],
    ['$q->with(\'employee:id,nik\');', 'nik'],
    ['$q->with(\'employee:id, nik\');', 'nik'],
    ['$rules = \'unique:employees,nik\';', 'nik'],
    ['compact(\'nik\');', 'nik'],
    ['$q->whereNik($x);', 'whereNik'],
    ['Employee::wherenik($x);', 'wherenik'],
    ['$q->orWhereNikIndex($x);', 'orWhereNikIndex'],
    ['$q->whereNameAndPassportNumber($a, $b);', 'whereNameAndPassportNumber'],
    ['$q->whereNikOrName($a, $b);', 'whereNikOrName'],
    ['$action->handle(nik: $x);', 'nik'],
    ['$q->whereRaw(\'NIK = ?\', [$x]);', 'nik'],
    ['$q->selectRaw(\'left(nik, 6) as kode\');', 'nik'],
    ['DB::raw(\'count(distinct nik) total\');', 'nik'],
    ['DB::select(\'select Nik from employees\');', 'nik'],
    ['DB::select(\'values (NIK)\');', 'nik'],
    ['DB::selectOne(\'values (NIK)\');', 'nik'],
    ['DB::statement(\'analyze employees (NIK)\');', 'nik'],
    ['DB::unprepared(\'analyze employees (NIK)\');', 'nik'],
    ['$q->where(\'nik->kode\', $x);', 'nik'],
    ['$rules = [\'employees.*.nik\' => \'required\'];', 'nik'],
    ['$sql = \'select id from employees where nik_index = ?\';', 'nik_index'],
    ['$sql = "update {$t} set nik = null";', 'nik'],
    ["\$sql = <<<SQL\n    select e.nik from {\$t} e\n    SQL;", 'nik'],
    ["\$sql = <<<'SQL'\n    coalesce(nik, '-') x\n    SQL;", 'nik'],
]);

test('kata mirip, komentar, dan teks biasa diizinkan', function (string $code) {
    expect(identityReads('<?php namespace App; '.$code))->toBe([]);
})->with([
    ['$teknik = $e->teknik; $unik = [\'teknik\', \'unik\', \'nikah\', \'nik_lama\', \'foo_nik\'];'],
    ['$e->nikah; $e->Nik; $q->whereTeknik($x); $q->whereNikah($x); $q->whereRaw(\'teknik = 1\');'],
    ["// \$e->nik; 'nik'\n# nik\n/* \$e['nik'] */"],
    ['/** Membaca $employee->nik dan \'nik\'. */ function f() {}'],
    ['$pesan = \'NIK wajib diisi\'; $label = \'NIK\'; $lain = "Nomor nik {$n} sudah dipakai.";'],
    ['$pesan = \'Isi NIK, lalu simpan.\'; $x = \'Kolom passport_number kosong\';'],
    ['SensitiveValue::Nik; SensitiveValue::BankAccount; $x = [\'passport\', \'residence_permit\', \'bpjs_health\'];'],
    ['$nik = $masukan; echo "Halo {$nik}";'],
    ['$saldo->withdraw(\'Isi NIK dulu\');'],
]);

test('baris di dalam SQL banyak baris disebut tepat', function () {
    $code = "<?php\n\$sql = <<<SQL\n    select id,\n        nik\n    from employees\n    SQL;\n\$x = \$e\n    ->nik;";

    expect(identityReads($code))->toBe([[4, 'nik'], [8, 'nik']]);
});
