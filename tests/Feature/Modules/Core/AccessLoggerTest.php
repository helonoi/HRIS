<?php

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Exceptions\AccessLogFailed;
use App\Modules\Core\Models\AccessLog;
use App\Modules\Core\Services\DatabaseAccessLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_FIKTIF = 9971010101010001;

function catatAkses(User $pelaku, Model|string $subjek, AccessAction $aksi = AccessAction::View): void
{
    // Savepoint, supaya transaksi tes tetap bisa dipakai setelah PostgreSQL menolak sebuah perintah.
    DB::transaction(fn () => app(AccessLogger::class)->record($pelaku, $aksi, $subjek));
}

/** @return list<array<string, mixed>> */
function isiCatatanAkses(): array
{
    return DB::table('access_logs')->orderBy('id')->get()->map(fn (stdClass $baris): array => (array) $baris)->all();
}

/** Seolah dibaca dari database dengan id itu. */
function penggunaBerId(mixed $id): User
{
    return (new User)->newFromBuilder(['id' => $id]);
}

beforeEach(function () {
    [$this->pelaku, $this->subjek] = User::factory()->count(2)->create()->all();
});

it('menulis satu baris lengkap untuk setiap aksi dalam request HTTP', function (AccessAction $aksi, string $nilai) {
    $this->travelTo('2027-01-15 08:30:00');
    Route::get('/uji-akses', fn () => catatAkses($this->pelaku, $this->subjek, $aksi));

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::7'])
        ->get('/uji-akses', ['User-Agent' => 'Peramban Uji/1.0'])->assertOk();

    expect(isiCatatanAkses())->toBe([[
        'id' => AccessLog::query()->sole()->id,
        'user_id' => $this->pelaku->id, 'action' => $nilai,
        'subject_type' => User::class, 'subject_id' => $this->subjek->id,
        'ip_address' => '2001:db8::7', 'user_agent' => 'Peramban Uji/1.0',
        'created_at' => '2027-01-15 08:30:00+00',
    ]])->and(AccessLog::query()->sole()->action)->toBe($aksi);
})->with([[AccessAction::View, 'lihat'], [AccessAction::Export, 'ekspor'], [AccessAction::Download, 'unduh']]);

it('mencatat daftar dengan id subjek null dan ejaan resmi nama class', function (string $subjek) {
    catatAkses($this->pelaku, $subjek);

    expect(isiCatatanAkses())->toHaveCount(1)
        ->and(isiCatatanAkses()[0])->toMatchArray(['subject_type' => User::class, 'subject_id' => null]);
})->with([User::class, '\\'.User::class, strtolower(User::class)]);

it('mengosongkan IP dan user agent dalam job, walau Laravel mengikat Request buatan', function () {
    // Sama seperti di queue worker: tes juga memakai Request dari SetRequestForConsole.
    expect(request()->ip())->toBe('127.0.0.1')->and(request()->userAgent())->toBe('Symfony');

    [$pelaku, $subjek] = [$this->pelaku, $this->subjek];
    dispatch(fn () => catatAkses($pelaku, $subjek))->onConnection('sync');

    expect(isiCatatanAkses())->toHaveCount(1)
        ->and(isiCatatanAkses()[0])->toMatchArray(['user_id' => $pelaku->id, 'ip_address' => null, 'user_agent' => null]);
});

it('membersihkan user agent yang akan ditolak PostgreSQL atau terlalu panjang', function () {
    Route::get('/uji-akses', fn () => catatAkses($this->pelaku, $this->subjek));

    $this->get('/uji-akses', ['User-Agent' => "A\0B\xFF".str_repeat('é', 5000)])->assertOk();

    expect(isiCatatanAkses()[0]['user_agent'])->toBe('AB?'.str_repeat('é', 997));
});

it('menolak subjek yang bukan model, tanpa mengulang isinya', function (string $subjek) {
    expect(fn () => catatAkses($this->pelaku, $subjek))
        ->toThrow(fn (InvalidArgumentException $galat) => expect($galat->getMessage())->not->toContain($subjek))
        ->and(isiCatatanAkses())->toBe([]);
})->with([(string) NIK_FIKTIF, 'App\Models\TidakAda', stdClass::class, Model::class]);

it('tidak menulis subjek yang ditolak ke stack trace', function () {
    // Bisa menyala di php.ini, dan dalam keadaan itu argumen tidak pernah ikut tertulis.
    ini_set('zend.exception_ignore_args', '0');

    try {
        catatAkses($this->pelaku, (string) NIK_FIKTIF);
        $this->fail('Seharusnya melempar exception.');
    } catch (InvalidArgumentException $galat) {
        // Hanya frame milik layanan. Pemanggil di tes ini juga memegang argumen yang sama.
        $argumen = array_column(array_filter($galat->getTrace(), fn (array $frame): bool => ($frame['class'] ?? '') === DatabaseAccessLogger::class), 'args', 'function');
    } finally {
        ini_restore('zend.exception_ignore_args');
    }

    expect(array_keys($argumen))->toBe(['subjectType', 'record'])
        ->and($argumen['subjectType'][0])->toBeInstanceOf(SensitiveParameterValue::class)
        ->and($argumen['record'][2])->toBeInstanceOf(SensitiveParameterValue::class);
});

it('menolak model yang belum tersimpan atau id-nya bukan bilangan bulat', function (Closure $model) {
    expect(fn () => catatAkses($this->pelaku, $model()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => catatAkses($model(), $this->subjek))->toThrow(InvalidArgumentException::class)
        ->and(isiCatatanAkses())->toBe([]);
})->with([
    'belum disimpan' => [fn () => User::factory()->make()],
    'belum disimpan, id diisi' => [fn () => (new User)->forceFill(['id' => NIK_FIKTIF])],
    'sudah dihapus' => [fn () => tap(User::factory()->create())->delete()],
    'dibaca tanpa kolom id' => [fn () => User::query()->select('name')->first()],
    'id berupa teks angka' => [fn () => penggunaBerId((string) NIK_FIKTIF)],
    'id berupa UUID' => [fn () => penggunaBerId('12ab34cd-0000-4000-8000-000000000000')],
]);

it('memakai id dari database, bukan id yang ditimpa pemanggil', function () {
    $id = $this->subjek->id;
    catatAkses($this->pelaku, $this->subjek->forceFill(['id' => NIK_FIKTIF]));

    expect(isiCatatanAkses()[0]['subject_id'])->toBe($id);
});

it('melempar exception tanpa IP, user agent, dan NIK bila database menolak', function (Closure $pelaku, Closure $subjek, string $sqlstate) {
    [$pelaku, $subjek] = [$pelaku->call($this), $subjek->call($this)];
    Route::get('/uji-akses', fn () => catatAkses($pelaku, $subjek));

    $galat = $this->get('/uji-akses', ['User-Agent' => 'Peramban Uji/1.0'])->assertInternalServerError()->exception;

    expect($galat)->toBeInstanceOf(AccessLogFailed::class)
        ->and($galat->sqlState)->toBe($sqlstate)
        ->and($galat->getPrevious())->toBeNull()
        ->and($galat->getMessage())->not->toContain('Peramban')->not->toContain('127.0.0.1')->not->toContain((string) NIK_FIKTIF)
        ->and(isiCatatanAkses())->toBe([]);
})->with([
    'pelaku tidak ada' => [fn () => penggunaBerId(999_999_999), fn () => $this->subjek, '23503'],
    'id subjek sepanjang NIK' => [fn () => $this->pelaku, fn () => penggunaBerId(NIK_FIKTIF), '23514'],
]);

it('menolak perubahan lewat model, termasuk tanpa event', function (Closure $ubah) {
    catatAkses($this->pelaku, $this->subjek);
    $lama = isiCatatanAkses();

    // LogicException berasal dari model. Bila perintahnya sampai ke database, hasilnya QueryException.
    expect(fn () => DB::transaction(fn () => $ubah(AccessLog::query()->sole())))->toThrow(LogicException::class)
        ->and(isiCatatanAkses())->toBe($lama);
})->with([
    'save' => [fn (AccessLog $log) => $log->forceFill(['subject_id' => null])->save()],
    'saveQuietly' => [fn (AccessLog $log) => $log->forceFill(['subject_id' => null])->saveQuietly()],
    'incrementQuietly' => [fn (AccessLog $log) => $log->incrementQuietly('subject_id')],
    'delete' => [fn (AccessLog $log) => $log->delete()],
    'deleteQuietly' => [fn (AccessLog $log) => $log->deleteQuietly()],
    'destroy' => [fn (AccessLog $log) => AccessLog::destroy($log->id)],
]);

it('menolak perubahan lewat SQL dan query builder, juga bila tidak ada baris yang kena', function (Closure $ubah) {
    catatAkses($this->pelaku, $this->subjek);
    $lama = isiCatatanAkses();

    expect(fn () => DB::transaction($ubah))->toThrow(QueryException::class, 'access_logs hanya bisa ditambah')
        ->and(isiCatatanAkses())->toBe($lama);
})->with([
    'UPDATE' => [fn () => DB::statement('UPDATE access_logs SET subject_id = NULL')],
    'DELETE' => [fn () => DB::statement('DELETE FROM access_logs')],
    'DELETE tanpa baris' => [fn () => DB::statement('DELETE FROM access_logs WHERE false')],
    'Eloquent update' => [fn () => AccessLog::query()->update(['subject_id' => null])],
    'Eloquent delete' => [fn () => AccessLog::query()->delete()],
]);

it('menolak penghapusan pengguna yang punya catatan', function () {
    catatAkses($this->pelaku, $this->subjek);

    expect(fn () => DB::transaction(fn () => $this->pelaku->delete()))->toThrow(QueryException::class, 'access_logs_user_id_foreign')
        ->and(isiCatatanAkses())->toHaveCount(1);
});

it('menolak semua aksi lewat policy', function (string $aksi) {
    expect(Gate::getPolicyFor(AccessLog::class))->not->toBeNull()
        ->and(Gate::forUser($this->pelaku)->allows($aksi, AccessLog::class))->toBeFalse()
        ->and(Gate::forUser($this->pelaku)->allows($aksi, new AccessLog))->toBeFalse();
})->with(['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete', 'aksiLain']);

it('naik lagi setelah turun, tanpa sisa trigger dan fungsi', function () {
    $migrasi = require database_path('migrations/2026_12_23_000001_create_access_logs_table.php');
    $sisa = fn (): array => [
        Schema::hasTable('access_logs'),
        DB::table('pg_trigger')->where('tgname', 'access_logs_append_only')->count(),
        DB::table('pg_proc')->where('proname', 'access_logs_append_only')->count(),
    ];

    expect($sisa())->toBe([true, 1, 1]);
    $migrasi->down();
    expect($sisa())->toBe([false, 0, 0]);
    $migrasi->up();
    expect($sisa())->toBe([true, 1, 1]);
});
