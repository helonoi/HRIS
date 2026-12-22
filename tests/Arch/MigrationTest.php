<?php

use PhpParser\Node;
use PhpParser\NodeFinder;
use Tests\Arch\Support\SourceScanner;

// Method Blueprint yang menghasilkan kolom tanggal-waktu tanpa zona waktu. Padanan yang benar
// berakhiran Tz. time() tidak dilarang: itu jam tanpa tanggal, misalnya jam mulai shift.
const COLUMNS_WITHOUT_TIMEZONE = [
    'timestamp', 'timestamps', 'nullabletimestamps', 'softdeletes',
    'datetime', 'datetimes', 'softdeletesdatetime',
];

/** @return list<string> */
function migrationFiles(): array
{
    $files = [
        ...SourceScanner::phpFiles('database/migrations'),
        ...preg_grep('#/migrations/#i', SourceScanner::phpFiles('app/Modules')),
    ];

    // Repo sudah punya migrasi bawaan; daftar kosong berarti jalurnya salah.
    expect($files)->not->toBeEmpty();

    return $files;
}

/** @return list<array{int, string}> */
function missingDown(string $code): array
{
    $down = (new NodeFinder)->findFirst(
        SourceScanner::parse($code),
        fn (Node $node) => $node instanceof Node\Stmt\ClassMethod && $node->name->toLowerString() === 'down',
    );

    return $down === null ? [[1, 'tidak punya down()']] : [];
}

/** @return list<array{int, string}> */
function columnsWithoutTimezone(string $code): array
{
    $found = SourceScanner::calls($code, [], COLUMNS_WITHOUT_TIMEZONE);

    // Jalur tingkat rendah: $table->addColumn('timestamp', ...).
    foreach ((new NodeFinder)->findInstanceOf(SourceScanner::parse($code), Node\Expr\MethodCall::class) as $call) {
        $type = ($call->args[0] ?? null)?->value;

        if ($call->name instanceof Node\Identifier && $call->name->toLowerString() === 'addcolumn'
            && $type instanceof Node\Scalar\String_ && in_array(strtolower($type->value), ['timestamp', 'datetime'], true)) {
            $found[] = [$call->getStartLine(), "addColumn({$type->value})"];
        }
    }

    return $found;
}

test('setiap migrasi punya down()', function () {
    expect(SourceScanner::scan(migrationFiles(), missingDown(...)))->toBe([]);
});

test('migrasi tidak membuat kolom waktu tanpa zona waktu', function () {
    expect(SourceScanner::scan(migrationFiles(), columnsWithoutTimezone(...)))->toBe([]);
});

test('pemeriksa migrasi membedakan yang benar dan yang salah', function () {
    expect(missingDown('<?php return new class { public function up() {} /* down() */ };'))->not->toBeEmpty()
        ->and(missingDown('<?php return new class { public function down(): void {} };'))->toBeEmpty();

    foreach (COLUMNS_WITHOUT_TIMEZONE as $method) {
        expect(columnsWithoutTimezone("<?php \$table->{$method}('x');"))->not->toBeEmpty();
    }

    expect(columnsWithoutTimezone('<?php $table->addColumn("dateTime", "x");'))->not->toBeEmpty();

    $allowed = '<?php $table->timestampTz("a"); $table->timestampsTz(); $table->softDeletesTz(); $table->dateTimeTz("b"); $table->time("c"); $table->addColumn("timestampTz", "d"); $x = now()->timestamp;';

    expect(columnsWithoutTimezone($allowed))->toBeEmpty();
});
