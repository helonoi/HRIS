<?php

use App\Models\User;
use App\Modules\Core\Encryption\PostgresErrorCleaner;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_GALAT_PG = '9971030303030003';
const NAMA_GALAT_PG = 'Uji Galat';

// SQLSTATE => [kolom, isi, teks yang harus tetap ada di pesan].
const KASUS_GALAT_PG = [
    '23505' => ['nama, kode', [NAMA_GALAT_PG, NIK_GALAT_PG], '"uji_galat_pg_kode_unik"'],
    '23502' => ['kode, nama', [NIK_GALAT_PG.'0', null], '"nama"'],
    '23514' => ['nama, nik', [NAMA_GALAT_PG, NIK_GALAT_PG], '"uji_galat_pg_nik_polos"'],
    '23503' => ['nama, atasan', [NAMA_GALAT_PG, NIK_GALAT_PG.'0'], '"uji_galat_pg_atasan_ada"'],
    // Isinya meniru teks PostgreSQL, supaya tertangkap bila pembersih menebak dari kata.
    '22P02' => ['nama, umur', [NAMA_GALAT_PG, "x\nDETAIL:  Key (".NIK_GALAT_PG.')=(deadlock detected)'], PostgresErrorCleaner::HIDDEN],
    '22003' => ['nama, umur', [NAMA_GALAT_PG, NIK_GALAT_PG], PostgresErrorCleaner::HIDDEN],
    '22008' => ['nama, lahir', [NAMA_GALAT_PG, '1990-13-45'], PostgresErrorCleaner::HIDDEN],
];

/** Di dalam savepoint, supaya transaksi milik RefreshDatabase tetap bisa dipakai. */
function jalankanGalatPg(string $sqlstate): void
{
    [$kolom, $isi] = KASUS_GALAT_PG[$sqlstate];
    DB::transaction(fn () => DB::insert("insert into uji_galat_pg ({$kolom}) values (?, ?)", $isi));
}

function tangkapGalatPg(Closure $aksi): PDOException
{
    try {
        $aksi();
    } catch (PDOException $e) {
        return $e;
    }

    throw new LogicException('Perintah uji seharusnya gagal.');
}

/** @return list<string> data fiktif yang ditemukan di teks, atau di exception beserta seluruh `previous`-nya */
function bocorGalatPg(string|Throwable $sumber): array
{
    $teks = (string) $sumber;
    for ($e = $sumber; $e instanceof Throwable; $e = $e->getPrevious()) {
        $teks .= implode("\n", [...($e->errorInfo ?? []), ...($e->columns ?? [])]);
    }

    return array_values(array_filter([NIK_GALAT_PG, NAMA_GALAT_PG, '1990-13-45'], fn (string $nilai) => str_contains($teks, $nilai)));
}

/** Koneksi di luar transaksi tes. Tabelnya sementara, jadi hilang saat koneksinya ditutup. */
function koneksiGalatPg(): Connection
{
    config(['database.connections.galat_pg' => config('database.connections.pgsql')]);

    return tap(DB::connection('galat_pg'))->statement('create temp table uji_tunda_pg (kode text constraint uji_tunda_pg_unik unique deferrable initially deferred)');
}

/** Diputus dari sisi server, dan baru kembali setelah prosesnya benar-benar berhenti. */
function putuskanGalatPg(Connection $koneksi): void
{
    expect(DB::scalar('select pg_terminate_backend(?, 5000)', [$koneksi->scalar('select pg_backend_pid()')]))->toBeTrue();
}

beforeEach(function () {
    DB::statement(<<<'SQL'
        create table uji_galat_pg (id serial, nama text not null default '-', umur integer, lahir date,
            kode text constraint uji_galat_pg_kode_unik unique,
            nik text constraint uji_galat_pg_nik_polos check (nik !~ '^\d{16}$'),
            atasan text constraint uji_galat_pg_atasan_ada references uji_galat_pg (kode))
        SQL);
    DB::table('uji_galat_pg')->insert(['kode' => NIK_GALAT_PG]);
});

afterEach(fn () => DB::purge('galat_pg'));

it('membersihkan exception, failed_jobs, dan file log', function (string $sqlstate) {
    $log = tempnam(sys_get_temp_dir(), 'galat-pg');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
    dispatch(static fn () => jalankanGalatPg($sqlstate))->onConnection('database');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    $tersimpan = ['failed_jobs' => DB::table('failed_jobs')->sole()->exception, 'log' => file_get_contents($log)];
    unlink($log);
    $e = tangkapGalatPg(fn () => jalankanGalatPg($sqlstate));

    expect(array_map(bocorGalatPg(...), ['exception' => $e, ...$tersimpan]))->toBe(['exception' => [], 'failed_jobs' => [], 'log' => []])
        ->and($tersimpan)->each->toContain("SQLSTATE[{$sqlstate}]")
        ->and($e::class)->toBe($sqlstate === '23505' ? UniqueConstraintViolationException::class : QueryException::class)
        ->and([$e->getCode(), $e->errorInfo[0], $e->getPrevious()->getCode()])->toBe([$sqlstate, $sqlstate, $sqlstate])
        ->and($e->getMessage())->toContain("SQLSTATE[{$sqlstate}]", KASUS_GALAT_PG[$sqlstate][2]);
})->with(array_map(strval(...), array_keys(KASUS_GALAT_PG)));

it('membersihkan constraint deferrable yang dilanggar saat COMMIT', function (bool $langsung) {
    $koneksi = koneksiGalatPg();
    $isi = fn () => $koneksi->insert('insert into uji_tunda_pg values (?), (?)', [NIK_GALAT_PG, NIK_GALAT_PG]);
    $e = tangkapGalatPg(fn () => $langsung
        ? [$koneksi->beginTransaction(), $isi(), $koneksi->commit()]
        : $koneksi->transaction($isi));

    expect([bocorGalatPg($e), $e->getCode(), $e->errorInfo[0]])->toBe([[], '23505', '23505'])
        ->and($e)->not->toBeInstanceOf(QueryException::class)
        ->and($e->getMessage())->toContain('"uji_tunda_pg_unik"');
})->with(['DB::transaction()' => false, 'commit()' => true]);

it('membersihkan jalan keluar lain dan teks bebas', function (string $sqlstate, Closure $aksi) {
    $e = tangkapGalatPg($aksi);

    // SQL di sini memuat nilainya langsung, jadi yang diperiksa hanya pesan dari server.
    expect(bocorGalatPg($e->getPrevious() ?? $e))->toBe([])
        ->and($e->getCode())->toBe($sqlstate);
})->with([
    'unprepared()' => ['22P02', fn () => DB::unprepared("select 'x".NIK_GALAT_PG."'::int")],
    'PDO di dalam transaksi' => ['22P02', fn () => DB::transaction(fn () => DB::connection()->getPdo()->exec("select 'x".NIK_GALAT_PG."'::int"))],
    'cursor() yang gagal di tengah' => ['22P02', function () {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_PREFETCH, 0);
        iterator_to_array(DB::cursor('select (case n when 2000 then ? else n::text end)::int from generate_series(1, 3000) n', ['x'.NIK_GALAT_PG]));
    }],
    'RAISE' => ['P0001', fn () => DB::unprepared("do $$ begin raise '".NIK_GALAT_PG."'; end $$")],
    'RAISE dengan SQLSTATE constraint' => ['23514', fn () => DB::unprepared("do $$ begin raise '".NIK_GALAT_PG."' using errcode = '23514'; end $$")],
    'to_tsquery()' => ['42601', fn () => DB::select('select to_tsquery(?)', [NIK_GALAT_PG.' x'])],
]);

it('tetap memberi nama index dan kolom yang benar', function (string $kolom, array $hasil) {
    DB::statement("create unique index uji_galat_pg_dua on uji_galat_pg ({$kolom})");
    $simpan = fn () => DB::table('uji_galat_pg')->insert(['nama' => 'Key ('.NIK_GALAT_PG.')=', 'umur' => 7]);
    $e = tangkapGalatPg(fn () => [$simpan(), DB::transaction($simpan)]);

    expect([$e->index, $e->columns, bocorGalatPg($e)])->toBe(['uji_galat_pg_dua', $hasil, []]);
})->with([
    'dua kolom' => ['nama, umur', ['nama', 'umur']],
    // Laravel tidak mengenali kolom pada index ekspresi, lalu terkecoh oleh nilainya.
    'ekspresi' => ['upper(nama), umur', []],
]);

it('tetap menjalankan createOrFirst dan firstOrCreate saat bertabrakan', function () {
    $ada = User::factory()->create();
    $isi = ['name' => 'Uji', 'password' => 'uji'];
    expect(User::query()->createOrFirst(['email' => $ada->email], $isi)->id)->toBe($ada->id);

    // Meniru proses lain yang menyimpan email yang sama tepat sesudah pencarian firstOrCreate() kosong.
    $perintah = 0;
    DB::listen(function () use (&$perintah, $isi) {
        ++$perintah === 1 && DB::table('users')->insert(['email' => 'uji@example.test', ...$isi, 'name' => 'Lebih Dulu']);
    });

    expect(User::query()->firstOrCreate(['email' => 'uji@example.test'], $isi)->name)->toBe('Lebih Dulu');
});

it('tersambung lagi setelah diputus server', function (Closure $aksi, ?string $galat) {
    $koneksi = koneksiGalatPg();
    $kode = rescue(fn () => [$aksi($koneksi), null][1], fn (PDOException $e) => $e->getCode(), false);
    // Di tengah transaksi galatnya tetap keluar, tetapi koneksi yang mati harus sudah dibuang Laravel.
    expect([$kode, $koneksi->getRawPdo() === null, $koneksi->transactionLevel()])->toBe([$galat, $galat !== null, 0])
        ->and($koneksi->scalar('select 1'))->toBe(1);
})->with([
    'saat perintah' => [fn (Connection $k) => [putuskanGalatPg($k), $k->select('select 1')], null],
    'saat BEGIN' => [fn (Connection $k) => [putuskanGalatPg($k), $k->transaction(fn () => null)], null],
    'saat COMMIT' => [fn (Connection $k) => $k->transaction(fn () => putuskanGalatPg($k)), 'HY000'],
    'saat ROLLBACK' => [fn (Connection $k) => [$k->beginTransaction(), putuskanGalatPg($k), $k->rollBack()], 'HY000'],
]);

it('mencoba ulang transaksi yang deadlock', function (bool $bertingkat) {
    $koneksi = koneksiGalatPg();
    // Hanya koneksi ini yang cepat memeriksa deadlock, jadi selalu koneksi ini yang dibatalkan.
    $koneksi->statement("set deadlock_timeout = '10ms'");
    $lawan = pg_connect(vsprintf("host='%s' port='%s' dbname='%s' user='%s' password='%s'",
        array_map($koneksi->getConfig(...), ['host', 'port', 'database', 'username', 'password'])), PGSQL_CONNECT_FORCE_NEW);
    pg_query($lawan, "set deadlock_timeout = '1min'; select pg_advisory_lock(85002)");
    $percobaan = 0;
    $isi = function () use ($koneksi, $lawan, &$percobaan) {
        if (++$percobaan === 1) {
            $koneksi->select('select pg_advisory_xact_lock(85001)');
            pg_send_query($lawan, 'select pg_advisory_lock(85001)');
            retry(500, fn () => DB::scalar('select 1 from pg_locks where pid = ? and not granted', [pg_get_pid($lawan)])
                ?? throw new LogicException('Koneksi lawan tidak mengantre.'), 10);
            $koneksi->select('select pg_advisory_xact_lock(85002)');
        }
    };
    $koneksi->transaction($bertingkat ? fn () => $koneksi->transaction($isi) : $isi, 2);
    pg_close($lawan);

    expect($percobaan)->toBe(2);
})->with(['satu tingkat' => false, 'bertingkat' => true]);
