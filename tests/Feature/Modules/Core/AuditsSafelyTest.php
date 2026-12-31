<?php

use App\Models\User;
use App\Modules\Core\Casts\RupiahCast;
use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Enums\RoundingRule;
use App\Modules\Core\Exceptions\AuditFailed;
use App\Modules\Core\Models\Audit;
use App\Modules\Core\Services\AuditMask;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Auditable as TraitPaket;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Drivers\Database;
use OwenIt\Auditing\Events\AuditCustom;
use OwenIt\Auditing\Events\Auditing;
use Tests\Feature\Modules\Core\ModelUjiAudit;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan. Sebagai id, angkanya
// melanggar batas di tabel audits, sehingga penulisan auditnya gagal.
const NIK_UJI_AUDIT = 9971020202020002;

const DISAMARKAN = '[BERUBAH]';

class ModelUjiTanpaIzin extends Model implements Auditable
{
    use AuditsSafely;

    protected $table = 'uji_audit';

    protected $guarded = [];
}

class ModelUjiTraitPaket extends Model implements Auditable
{
    use TraitPaket;

    protected $table = 'uji_audit';

    protected $guarded = [];
}

/** Menimpa save(), sehingga perubahannya tidak dibungkus transaksi milik trait. */
class ModelUjiMenimpaSave extends ModelUjiTanpaIzin
{
    use AuditsSafely;

    public array $auditInclude = [];

    public function save(array $options = [])
    {
        return Model::save($options);
    }
}

/** Melepas pengaman lapis pertama. */
class ModelUjiMembocorkan extends ModelUjiAudit
{
    public function transformAudit(array $data): array
    {
        $nik = (string) NIK_UJI_AUDIT;

        return ['new_values' => ['nik' => $nik, 'catatan' => null, $nik => 1, "nik_{$nik}" => 1, 'nama' => [$nik]],
            'old_values' => $nik, 'url' => $nik, 'tags' => $nik, 'auditable_id' => $nik, 'event' => $nik, 'context' => $nik];
    }

    public function generateTags(): array
    {
        return [(string) NIK_UJI_AUDIT];
    }
}

function buatTabelUjiAudit(): void
{
    Schema::create('uji_audit', function (Blueprint $table) {
        $table->id();
        foreach (['nama', 'catatan', 'nik', 'nik_index', 'rekening', 'pin', 'token'] as $kolom) {
            $table->text($kolom)->nullable();
        }
        $table->bigInteger('gaji')->nullable();
        $table->bigInteger('jumlah')->default(8_766_000);
        $table->timestampsTz();
        $table->softDeletesTz();
    });
    Schema::create('uji_audit_rekan', function (Blueprint $table) {
        $table->bigInteger('uji_id');
        $table->bigInteger('rekan_id');
        $table->bigInteger('tunjangan')->nullable();
    });
}

/**
 * Keluar dari transaksi milik RefreshDatabase, supaya hanya transaksi milik kode yang membatalkan
 * perubahan. RefreshDatabase mengenali keadaan ini dan mengosongkan database sebelum tes berikutnya.
 */
function keluarDariTransaksiTes(): void
{
    DB::rollBack();
    expect(DB::transactionLevel())->toBe(0);
    buatTabelUjiAudit();
}

/** @return array<string, mixed> */
function dataUjiAudit(array $ubah = []): array
{
    return [...['nama' => 'Uji Satu', 'catatan' => 'catatan bebas', 'nik' => (string) NIK_UJI_AUDIT,
        'nik_index' => hash_hmac('sha256', (string) NIK_UJI_AUDIT, 'uji'), 'rekening' => '8810077001',
        'pin' => 'pin-uji', 'gaji' => 7_654_321], ...$ubah];
}

/** Baris uji yang dimasukkan tanpa audit, dengan id yang membuat penulisan auditnya gagal. */
function barisGagalAudit(array $ubah = []): ModelUjiAudit
{
    ModelUjiAudit::query()->insert(['id' => NIK_UJI_AUDIT, 'nama' => 'Lama', 'gaji' => 100, ...$ubah]);

    return ModelUjiAudit::withTrashed()->sole();
}

/** @return list<array{string, array<string, mixed>, array<string, mixed>}> kejadian, nilai lama, nilai baru */
function isiAudit(): array
{
    return Audit::query()->orderBy('id')->get()->map(fn (Audit $a): array => [$a->event, $a->old_values, $a->new_values])->all();
}

/** Seluruh kolom setiap baris sebagai teks. */
function teksAudit(): string
{
    return (string) DB::scalar("select string_agg(audits::text, ' ') from audits");
}

/**
 * Nilai yang ditemukan di teks. Bukan `not->toContain(...$nilai)`, yang sudah lulus bila satu saja tidak ada.
 *
 * @param  list<string|int>  $nilai
 * @return list<string|int>
 */
function nilaiBocor(string $teks, array $nilai): array
{
    return array_values(array_filter($nilai, fn (string|int $n): bool => str_contains($teks, (string) $n)));
}

beforeEach(fn () => buatTabelUjiAudit());

it('tidak meninggalkan nilai, ciphertext, atau blind index saat membuat, mengubah, dan menghapus', function () {
    $mentah = [];
    $catat = function () use (&$mentah) {
        $baris = (array) DB::table('uji_audit')->first();
        array_push($mentah, ...array_values(array_intersect_key($baris, array_flip(['catatan', 'nik', 'nik_index', 'rekening', 'pin', 'gaji']))));
    };

    $model = ModelUjiAudit::create(dataUjiAudit());
    $catat();
    $model->update(dataUjiAudit(['nama' => 'Uji Dua', 'nik' => '9971030303030003', 'nik_index' => 'indeks-baru', 'rekening' => '8810077002', 'pin' => 'pin-baru', 'gaji' => 8_765_432, 'catatan' => 'lain']));
    $catat();
    $model->increment('jumlah', 543);
    $model->forceDelete();

    $samar = array_fill_keys(['catatan', 'nik', 'nik_index', 'rekening', 'pin', 'gaji'], DISAMARKAN);
    expect(isiAudit())->toEqual([
        ['created', [], ['nama' => 'Uji Satu', 'jumlah' => DISAMARKAN, ...$samar]],
        ['updated', ['nama' => 'Uji Satu', ...$samar], ['nama' => 'Uji Dua', ...$samar]],
        ['updated', ['jumlah' => DISAMARKAN], ['jumlah' => DISAMARKAN]],
        ['deleted', ['nama' => 'Uji Dua', 'jumlah' => DISAMARKAN, ...$samar], []],
    ])->and($mentah)->toHaveCount(12)
        ->and(nilaiBocor(teksAudit(), [...$mentah, NIK_UJI_AUDIT, '9971030303030003', '8810077001', '8810077002', 8_766_000, 8_766_543, 'pin-uji', 'pin-baru']))->toBe([]);
});

it('mencatat kolom sensitif yang kosong dan terisi sama persis', function () {
    $kosong = ModelUjiAudit::create(['nama' => 'Uji Satu']);
    $terisi = ModelUjiAudit::create(dataUjiAudit());
    $kosong->update(['nik' => '9971030303030003', 'gaji' => 1]);
    $terisi->update(['nik' => null, 'gaji' => null]);

    // Teks mentah, karena urutan kolom pun tidak boleh berbeda.
    $baris = DB::table('audits')->orderBy('id')->get(['old_values', 'new_values'])->map(fn (stdClass $b) => (array) $b)->all();
    expect($baris)->toHaveCount(4)->and($baris[0])->toBe($baris[1])->and($baris[2])->toBe($baris[3])
        ->and($baris[2]['old_values'])->toBe($baris[2]['new_values']);
});

it('tetap menyamarkan kolom sensitif yang masuk daftar izin', function (string $cast, mixed $nilai) {
    $model = (new ModelUjiAudit)->mergeCasts(['catatan' => $cast]);
    $model->auditInclude = ['catatan'];
    $model->forceFill(['catatan' => value($nilai)])->save();

    expect(isiAudit()[0][2]['catatan'])->toBe(DISAMARKAN);
})->with([
    'encrypted' => ['encrypted', 'rahasia'],
    'encrypted:array' => ['encrypted:array', ['rahasia']],
    'encrypted:json' => ['encrypted:json', ['rahasia']],
    'encrypted:collection' => ['encrypted:collection', ['rahasia']],
    'encrypted:object' => ['encrypted:object', ['rahasia']],
    'AsEncryptedArrayObject' => [AsEncryptedArrayObject::class, ['rahasia']],
    'AsEncryptedCollection' => [AsEncryptedCollection::class, ['rahasia']],
    'AsEncryptedCollection dengan parameter' => [AsEncryptedCollection::using(''), ['rahasia']],
    'hashed' => ['hashed', 'rahasia'],
    'RupiahCast' => [RupiahCast::class, 123],
    'RupiahCast dengan parameter' => [RupiahCast::class.':x', 123],
    'dienkripsi tanpa cast' => ['string', fn () => Crypt::encryptString('rahasia')],
    'blind index tanpa $hidden' => ['string', hash('sha256', 'rahasia')],
    'nilai dari SQL' => ['string', fn () => DB::raw("'rahasia'")],
]);

it('mencatat nilai kolom biasa yang diizinkan', function (string $cast, mixed $nilai, mixed $tercatat) {
    // Memuat alias Date milik Laravel. Nama class tidak membedakan huruf, jadi `date` tidak boleh terbaca sebagai class itu.
    expect(class_exists('Date'))->toBeTrue();

    $model = (new ModelUjiAudit)->mergeCasts(['catatan' => $cast]);
    $model->auditInclude = ['catatan'];
    $model->forceFill(['catatan' => $nilai])->save();

    expect(isiAudit()[0][2]['catatan'])->toBe($tercatat);
})->with([
    'teks' => ['string', 'aktif', 'aktif'],
    'angka' => ['integer', 12, 12],
    'desimal' => ['decimal:2', '1.5', '1.5'],
    'tanggal' => ['date', '2027-01-15', '2027-01-15 00:00:00'],
    'tanggal dan jam' => ['datetime', '2027-01-15 08:30:00', '2027-01-15 08:30:00'],
    'tanggal dan jam berformat' => ['datetime:Y-m-d H:i', '2027-01-15 08:30:00', '2027-01-15 08:30:00'],
    'enum' => [RoundingRule::class, RoundingRule::Floor, 'Floor'],
]);

it('mengizinkan semua cast bawaan Laravel kecuali yang terenkripsi, di-hash, atau tidak untuk ditulis di model', function () {
    expect(class_exists('Date'))->toBeTrue();
    $bawaan = (new ReflectionProperty(Model::class, 'primitiveCastTypes'))->getValue();

    $ditolak = array_filter($bawaan, function (string $cast): bool {
        $model = (new ModelUjiAudit)->mergeCasts(['catatan' => $cast]);
        $model->auditInclude = ['catatan'];

        return AuditMask::allowedColumns($model) === [];
    });

    expect(array_values($ditolak))->toBe(['array', 'collection', 'custom_datetime', 'encrypted', 'encrypted:array', 'encrypted:collection',
        'encrypted:json', 'encrypted:object', 'hashed', 'immutable_custom_datetime', 'json', 'json:unicode', 'object']);
});

it('menyamarkan kolom dengan cast yang tidak dikenal', function (string $cast) {
    $model = (new ModelUjiAudit)->mergeCasts(['catatan' => $cast]);
    $model->auditInclude = ['catatan'];
    // Nilai mentah, karena mengisi atribut biasa membuat Laravel melempar galat untuk cast yang tidak ada.
    $model->setRawAttributes(['catatan' => 'rahasia'])->save();

    expect(isiAudit()[0][2]['catatan'])->toBe(DISAMARKAN);
})->with(['bukan class' => 'tidak_dikenal', 'class bawaan Laravel' => AsStringable::class, 'mirip cast bawaan' => 'DateTime', 'mirip encrypted' => 'Encrypted']);

it('tetap menyamarkan kolom $hidden walau dibuka dengan makeVisible() dan cast-nya diganti', function () {
    (new ModelUjiAudit)->makeVisible('nik')->mergeCasts(['nik' => 'string', 'gaji' => 'integer'])->forceFill(['nik' => '9971', 'gaji' => 5])->save();

    expect(isiAudit()[0][2])->toMatchArray(['nik' => DISAMARKAN, 'gaji' => DISAMARKAN]);
});

it('menyamarkan sekali lagi tepat sebelum disimpan, walau model membuka lapis pertama', function () {
    ModelUjiMembocorkan::create(['nama' => 'Uji']);

    expect(isiAudit())->toEqual([['created', [DISAMARKAN => DISAMARKAN],
        ['nik' => DISAMARKAN, 'catatan' => DISAMARKAN, 'nama' => DISAMARKAN, DISAMARKAN => DISAMARKAN]]])
        ->and(teksAudit())->not->toContain((string) NIK_UJI_AUDIT);
});

it('menolak model tanpa daftar izin, dengan trait bawaan paket, atau yang menimpa save()', function (string $class, string $pesan) {
    expect(fn () => $class::create(['nama' => 'Uji']))->toThrow(LogicException::class, $pesan)
        ->and(isiAudit())->toBe([]);
})->with([
    [ModelUjiTanpaIzin::class, 'ModelUjiTanpaIzin harus mengisi $auditInclude'],
    [ModelUjiTraitPaket::class, 'ModelUjiTraitPaket harus memakai trait '.AuditsSafely::class],
    [ModelUjiMenimpaSave::class, 'ModelUjiMenimpaSave menimpa save()'],
]);

it('menyamarkan di model, dan menolak driver bawaan paket serta pemulihan dari catatan', function () {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);

    // toAudit() milik model sudah tersamarkan, sebelum lapis kedua di AuditWriter.
    expect($model->setAuditEvent('created')->toAudit()['new_values'])->toMatchArray(['nama' => 'Uji', 'nik' => DISAMARKAN])
        ->and(fn () => (new Database)->audit($model))->toThrow(LogicException::class, 'hanya ditulis lewat AuditWriter')
        ->and(fn () => $model->transitionTo($model->audits()->sole()))->toThrow(LogicException::class, 'memulihkan')
        ->and(isiAudit())->toHaveCount(1);
});

it('menyamarkan kejadian kustom dan perubahan relasi', function () {
    [$satu, $dua] = [ModelUjiAudit::create(['nama' => 'Satu']), ModelUjiAudit::create(dataUjiAudit())];
    $satu->auditInclude[] = 'rekan';

    $satu->auditEvent = 'diperiksa';
    $satu->isCustomEvent = true;
    $satu->auditCustomOld = ['nama' => 'Satu', 'nik' => null];
    $satu->auditCustomNew = ['nama' => 'Dua', 'nik' => (string) NIK_UJI_AUDIT, 'lampiran' => ['nik' => NIK_UJI_AUDIT]];
    Event::dispatch(new AuditCustom($satu));
    // isCustomEvent tertinggal menyala, dan tidak boleh mengganggu pencatatan berikutnya.
    $satu->update(['nama' => 'Tiga']);

    $satu->auditAttach('rekan', $dua->id, ['tunjangan' => 1_234_567]);
    $satu->auditSync('rekan', [$dua->id => ['tunjangan' => 2_345_678]]);
    $satu->auditSync('rekan', [$dua->id]);
    $satu->auditSyncWithoutDetaching('rekan', [$satu->id]);
    $satu->auditDetach('rekan');
    $satu->auditDetach('rekan');

    $relasi = ['rekan' => DISAMARKAN];
    expect(array_slice(isiAudit(), 2))->toEqual([
        ['diperiksa', ['nama' => 'Satu', 'nik' => DISAMARKAN], ['nama' => 'Dua', 'nik' => DISAMARKAN, 'lampiran' => DISAMARKAN]],
        ['updated', ['nama' => 'Satu'], ['nama' => 'Tiga']],
        ['attach', $relasi, $relasi], ['sync', $relasi, $relasi], ['sync', $relasi, $relasi], ['detach', $relasi, $relasi],
    ])->and(nilaiBocor(teksAudit(), [NIK_UJI_AUDIT, 1_234_567, 2_345_678, 7_654_321]))->toBe([]);
});

it('mencatat kejadian tanpa nilai, dan tidak mencatat kolom yang dikecualikan', function () {
    $model = ModelUjiAudit::create(['nama' => 'Uji', 'token' => 'token-lama']);
    $model->update(['token' => 'token-baru']);
    $model->recordAuditEvent('password_diganti');

    expect(isiAudit())->toHaveCount(2)
        ->and(isiAudit()[0][2])->not->toHaveKey('token')
        ->and(isiAudit()[1])->toBe(['password_diganti', [], []])
        ->and(fn () => $model->recordAuditEvent('nik '.NIK_UJI_AUDIT))
        ->toThrow(fn (InvalidArgumentException $galat) => expect($galat->getMessage())->not->toContain((string) NIK_UJI_AUDIT));
});

it('mencatat pelaku dan IP, tanpa isi URL maupun user agent', function () {
    $pelaku = User::factory()->createQuietly();
    Route::get('/uji-audit/{nik}', fn () => ModelUjiAudit::create(['nama' => 'Uji']) ? 'ok' : '');

    $this->actingAs($pelaku)->withServerVariables(['REMOTE_ADDR' => '2001:db8::7'])
        ->get('/uji-audit/'.NIK_UJI_AUDIT.'?nik='.NIK_UJI_AUDIT, ['User-Agent' => "A\0B\xFF".NIK_UJI_AUDIT])->assertOk();

    expect((array) DB::table('audits')->sole())->toMatchArray(['user_type' => User::class, 'user_id' => $pelaku->id,
        'auditable_type' => ModelUjiAudit::class, 'auditable_id' => ModelUjiAudit::query()->sole()->id, 'ip_address' => '2001:db8::7', 'context' => 'uji-audit/{nik}'])
        ->and(teksAudit())->not->toContain((string) NIK_UJI_AUDIT);
});

it('mencatat perubahan dari artisan tanpa argumennya', function () {
    Artisan::command('uji:audit {nik}', function (): void {
        ModelUjiAudit::create(['nama' => 'Uji']);
    });
    $this->artisan('uji:audit', ['nik' => NIK_UJI_AUDIT])->assertSuccessful();

    expect(isiAudit())->toHaveCount(1)
        ->and((array) DB::table('audits')->sole())->toMatchArray(['user_id' => null, 'ip_address' => null])
        ->and(teksAudit())->not->toContain((string) NIK_UJI_AUDIT);
});

it('tidak membuat job antrean, juga bila antrean audit dinyalakan', function () {
    Queue::fake();
    config(['audit.queue' => ['enable' => true, 'connection' => 'redis'], 'audit.enabled' => false, 'audit.console' => false]);

    ModelUjiAudit::create(dataUjiAudit())->delete();

    Queue::assertNothingPushed();
    expect(isiAudit())->toHaveCount(2);
});

it('mengunci pengaturan audit tanpa env', function () {
    expect(file_get_contents(config_path('audit.php')))->not->toContain('env(')
        ->and(config('audit'))->toMatchArray(['enabled' => true, 'console' => true, 'queue' => ['enable' => false], 'threshold' => 0, 'resolvers' => []]);
});

it('tetap mencatat walau listener lain mengembalikan false', function () {
    // Didaftarkan sebelum model dinyalakan, jadi berjalan lebih dulu daripada observer bawaan paket.
    Model::clearBootedModels();
    Event::listen(['eloquent.created: '.ModelUjiAudit::class, Auditing::class], fn (): bool => false);

    ModelUjiAudit::create(['nama' => 'Uji']);

    expect(isiAudit())->toHaveCount(1);
});

it('membatalkan perubahan bila audit gagal, tanpa bantuan transaksi tes', function (?array $baris, Closure $ubah) {
    keluarDariTransaksiTes();
    $model = $baris === null ? new ModelUjiAudit(['id' => NIK_UJI_AUDIT, 'nama' => 'Baru']) : barisGagalAudit($baris);
    $lama = DB::table('uji_audit')->get()->all();
    $keadaan = [$model->exists, $model->wasRecentlyCreated, $model->getRawOriginal()];

    // Dua kali: sesudah gagal, model harus mencoba menulis lagi, bukan mengira sudah tersimpan.
    foreach ([1, 2] as $_) {
        expect(fn () => $ubah($model))->toThrow(AuditFailed::class)
            ->and(DB::transactionLevel())->toBe(0)
            ->and(DB::table('uji_audit')->get()->all())->toEqual($lama)
            ->and(DB::table('uji_audit_rekan')->count())->toBe(0)
            ->and([$model->exists, $model->wasRecentlyCreated, $model->getRawOriginal()])->toBe($keadaan);
    }
    expect(isiAudit())->toBe([]);
})->with([
    'save baru' => [null, fn (Model $m) => $m->save()],
    'saveOrIgnore' => [null, fn (Model $m) => $m->saveOrIgnore()],
    'update' => [[], fn (Model $m) => $m->update(['nama' => 'Baru'])],
    'increment' => [[], fn (Model $m) => $m->increment('jumlah', 5, ['nama' => 'Baru'])],
    'incrementEach' => [[], fn (Model $m) => $m->incrementEach(['jumlah' => 5])],
    'delete' => [[], fn (Model $m) => $m->delete()],
    'forceDelete' => [[], fn (Model $m) => $m->forceDelete()],
    'restore' => [['deleted_at' => '2027-01-15 08:30:00+00'], fn (Model $m) => $m->restore()],
    'auditAttach' => [[], fn (Model $m) => $m->auditAttach('rekan', 1)],
]);

it('menulis log kegagalan tanpa nilai kolom', function (string $sebab) {
    keluarDariTransaksiTes();
    $log = tempnam(sys_get_temp_dir(), 'uji-audit');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
    // Audit yang gagal, atau QueryException biasa: kolom gaji menolak teks.
    Route::get('/uji-audit', fn () => $sebab === AuditFailed::class
        ? ModelUjiAudit::create(['id' => NIK_UJI_AUDIT, ...dataUjiAudit()])
        : ModelUjiAudit::query()->insert(['nama' => 'Uji Satu', 'tidak_ada' => (string) NIK_UJI_AUDIT]));

    $galat = $this->get('/uji-audit')->assertInternalServerError()->exception;
    $isi = file_get_contents($log);
    unlink($log);

    expect($galat)->toBeInstanceOf($sebab)
        ->and($isi)->toContain(class_basename($sebab), 'SQLSTATE')
        // `eyJpdiI6` adalah awal setiap ciphertext Laravel.
        ->and(nilaiBocor($isi, [NIK_UJI_AUDIT, 'Uji Satu', '8810077001', 7_654_321, 'pin-uji', 'catatan bebas', 'eyJpdiI6']))->toBe([]);
})->with([AuditFailed::class, QueryException::class]);

it('mencatat pemulihan, dan tetap mencatat perubahan sesudahnya', function () {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);
    $model->delete();
    $model->restore();
    $model->update(['nama' => 'Baru']);

    expect(array_column(isiAudit(), 0))->toBe(['created', 'deleted', 'restored', 'updated']);
});

it('menghapus sementara setelah forceDelete() batal, dan barisnya bisa dipulihkan', function () {
    keluarDariTransaksiTes();
    $model = barisGagalAudit();
    expect(fn () => $model->forceDelete())->toThrow(AuditFailed::class);

    // Id yang wajar, supaya audit delete() berikutnya berhasil ditulis.
    DB::table('uji_audit')->update(['id' => 1]);
    $model->setRawAttributes(['id' => 1, 'nama' => 'Lama'], true)->delete();

    expect(ModelUjiAudit::query()->count())->toBe(0)
        ->and(ModelUjiAudit::onlyTrashed()->sole()->restore())->toBeTrue()
        ->and(ModelUjiAudit::query()->sole()->nama)->toBe('Lama');
});

/** Model di memori yang isinya berbeda dari database: `nama` Tersimpan dan `jumlah` 100. */
dataset('model berbeda dari database', [
    'belum disimpan' => [fn () => ModelUjiAudit::query()->sole()->fill(['nama' => 'Belum disimpan', 'jumlah' => 7])],
    'belum dimuat' => [fn () => ModelUjiAudit::query()->select('id')->sole()],
    'diubah proses lain' => [function () {
        DB::table('uji_audit')->update(['nama' => 'Usang', 'jumlah' => 7]);

        return tap(ModelUjiAudit::query()->sole(), fn () => DB::table('uji_audit')->update(['nama' => 'Tersimpan', 'jumlah' => 100]));
    }],
    'diubah listener' => [function () {
        DB::table('uji_audit')->update(['nama' => 'Usang', 'jumlah' => 7]);
        $simpan = fn () => DB::table('uji_audit')->where('jumlah', 7)->update(['nama' => 'Tersimpan', 'jumlah' => 100]);
        ModelUjiAudit::deleting($simpan);
        ModelUjiAudit::updating($simpan);

        return ModelUjiAudit::query()->sole();
    }],
]);

it('mencatat nilai dari database saat model dihapus', function (Closure $muat, string $hapus, int $sisa) {
    ModelUjiAudit::create(['nama' => 'Tersimpan', 'jumlah' => 100]);
    $model = $muat();
    $model->auditInclude = ['nama', 'jumlah', 'nik'];
    $model->{$hapus}();

    $samar = array_fill_keys(['catatan', 'nik', 'nik_index', 'rekening', 'pin', 'gaji'], DISAMARKAN);
    expect(isiAudit()[1])->toEqual(['deleted', ['nama' => 'Tersimpan', 'jumlah' => 100, ...$samar], []])
        ->and(ModelUjiAudit::withTrashed()->count())->toBe($sisa);
})->with('model berbeda dari database')->with(['sementara' => ['delete', 1], 'permanen' => ['forceDelete', 0]]);

it('mencatat angka dari database saat increment(), lalu saat dihapus', function (Closure $muat) {
    ModelUjiAudit::create(['nama' => 'Tersimpan', 'jumlah' => 100]);
    $model = $muat();
    $model->auditInclude = ['jumlah'];
    $model->increment('jumlah', 5);
    $model->delete();

    expect(isiAudit()[1])->toBe(['updated', ['jumlah' => 100], ['jumlah' => 105]])
        ->and(isiAudit()[2][1]['jumlah'])->toBe(105);
})->with('model berbeda dari database');

it('hanya mencatat kolom yang ditulis increment() dan sejenisnya, dan sisanya sekali saat save()', function (Closure $ubah, int $hasil) {
    $model = ModelUjiAudit::create(['nama' => 'Lama', 'jumlah' => 10]);
    $model->auditInclude = ['nama', 'jumlah', 'catatan'];
    $model->fill(['nama' => 'Baru', 'gaji' => 5]);
    $ubah($model);
    $model->save();
    $model->save();

    expect(array_slice(isiAudit(), 1))->toEqual([
        ['updated', ['jumlah' => 10, 'catatan' => null], ['jumlah' => $hasil, 'catatan' => 'isian']],
        ['updated', ['nama' => 'Lama', 'gaji' => DISAMARKAN], ['nama' => 'Baru', 'gaji' => DISAMARKAN]],
    ]);
})->with([
    'increment' => [fn (Model $m) => $m->increment('jumlah', 4, ['catatan' => 'isian']), 14],
    'decrement' => [fn (Model $m) => $m->decrement('jumlah', 4, ['catatan' => 'isian']), 6],
    'incrementEach' => [fn (Model $m) => $m->incrementEach(['jumlah' => 4], ['catatan' => 'isian']), 14],
    'decrementEach' => [fn (Model $m) => $m->decrementEach(['jumlah' => 4], ['catatan' => 'isian']), 6],
]);

it('tetap membatasi kolom increment() walau listener mencatat relasi di tengahnya', function () {
    $model = ModelUjiAudit::create(['nama' => 'Lama']);
    ModelUjiAudit::updating(fn (ModelUjiAudit $m) => $m->auditAttach('rekan', $m->id));
    $model->fill(['nama' => 'Baru'])->increment('jumlah');

    expect(array_column(isiAudit(), 0))->toBe(['created', 'attach', 'updated'])
        ->and(isiAudit()[2][2])->toBe(['jumlah' => DISAMARKAN]);
});

it('mengunci baris dengan kunci yang tidak bentrok dengan foreign key', function (string $ubah) {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);
    DB::enableQueryLog();
    $ubah === 'delete' ? $model->delete() : $model->increment('jumlah');

    // `for update` biasa saling menunggu bila dua transaksi baru menambah baris anak dari baris ini.
    expect(implode("\n", array_column(DB::getQueryLog(), 'query')))->toContain('for no key update');
})->with(['delete', 'increment']);

it('mencatat kolom JSON yang ditulis lewat isian tambahan increment()', function () {
    $model = ModelUjiAudit::create(['catatan' => '{"kota":"A"}']);
    $model->fill(['nama' => 'Baru'])->increment('jumlah', 1, ['catatan->kota' => 'B']);

    $samar = ['jumlah' => DISAMARKAN, 'catatan' => DISAMARKAN];
    expect(isiAudit()[1])->toEqual(['updated', $samar, $samar]);
});

it('tidak menyebut increment() sebagai pemulihan, dan tidak mencatat baris yang sudah tidak ada', function () {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);
    $model->delete();
    $model->fill(['deleted_at' => null])->increment('jumlah');
    $model->save();
    DB::table('uji_audit')->delete();
    $model->increment('jumlah');

    expect(array_column(isiAudit(), 0))->toBe(['created', 'deleted', 'updated', 'restored']);
});

it('tidak mencatat saveQuietly() dan perubahan lewat query builder', function () {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);
    $model->fill(['nama' => 'Baru'])->saveQuietly();
    ModelUjiAudit::query()->update(['nama' => 'Lain']);

    expect(isiAudit())->toHaveCount(1);
});

it('menolak mengubah atau menghapus catatan', function (string $galat, Closure $ubah) {
    $model = ModelUjiAudit::create(['nama' => 'Uji']);
    $lama = teksAudit();

    expect(fn () => DB::transaction(fn () => $ubah($model->audits()->sole())))->toThrow($galat, 'audit')
        ->and(teksAudit())->toBe($lama);
})->with([
    'UPDATE' => [QueryException::class, fn () => DB::statement("UPDATE audits SET event = 'x'")],
    'DELETE' => [QueryException::class, fn () => DB::statement('DELETE FROM audits')],
    'DELETE tanpa baris' => [QueryException::class, fn () => DB::statement('DELETE FROM audits WHERE false')],
    'model update' => [LogicException::class, fn (Audit $a) => $a->forceFill(['event' => 'x'])->saveQuietly()],
    'model delete' => [LogicException::class, fn (Audit $a) => $a->deleteQuietly()],
    'model create' => [LogicException::class, fn () => Audit::query()->create(['event' => 'x'])],
]);

it('menolak semua aksi lewat policy', function (string $aksi) {
    $pengguna = User::factory()->create();

    expect(Gate::getPolicyFor(Audit::class))->not->toBeNull()
        ->and(Gate::forUser($pengguna)->allows($aksi, Audit::class))->toBeFalse()
        ->and(Gate::forUser($pengguna)->allows($aksi, new Audit))->toBeFalse();
})->with(['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete', 'aksiLain']);

it('naik lagi setelah turun, tanpa sisa trigger dan fungsi', function () {
    $migrasi = require database_path('migrations/2026_12_23_000002_create_audits_table.php');
    $sisa = fn (): array => [
        Schema::hasTable('audits'),
        DB::table('pg_trigger')->where('tgname', 'audits_append_only')->count(),
        DB::table('pg_proc')->where('proname', 'audits_append_only')->count(),
    ];

    expect($sisa())->toBe([true, 1, 1]);
    $migrasi->down();
    expect($sisa())->toBe([false, 0, 0]);
    $migrasi->up();
    expect($sisa())->toBe([true, 1, 1]);
});
