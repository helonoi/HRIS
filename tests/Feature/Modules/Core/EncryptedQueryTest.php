<?php

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Core\Encryption\EncryptedQueryBuilder;
use App\Modules\Core\Encryption\PiiCipher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_KUERI_ENKRIPSI = '9971084508900011';
const NIK_LAIN_KUERI_ENKRIPSI = '9971084508900012';

class ModelUjiKueriEnkripsi extends Model
{
    use HasEncryptedColumns;

    protected $table = 'uji_kueri_enkripsi';

    protected $guarded = [];

    protected $hidden = ['nik'];

    protected function casts(): array
    {
        return ['nik' => EncryptedColumn::of(SensitiveValue::Nik)];
    }

    public function kantor(): BelongsTo
    {
        return $this->belongsTo(ModelUjiKantorEnkripsi::class, 'kantor_id');
    }
}

/** Laravel menyimpan model seperti ini lewat insertReturning() dan updateReturning(). */
class ModelUjiKueriEnkripsiSegar extends ModelUjiKueriEnkripsi
{
    protected array $refreshes = ['jumlah'];
}

/** Tidak punya kolom terenkripsi. Kolom `nik` miliknya hanya kebetulan bernama sama. */
class ModelUjiKantorEnkripsi extends Model
{
    protected $table = 'uji_kantor_enkripsi';

    protected $guarded = [];

    public $timestamps = false;

    public function pegawai(): HasMany
    {
        return $this->hasMany(ModelUjiKueriEnkripsi::class, 'kantor_id');
    }
}

function indexKueriEnkripsi(string $nik): string
{
    return new PiiCipher()->blindIndex('nik', $nik);
}

/** @return list<int> id baris yang ditemukan dengan nomor ini */
function cariKueriEnkripsi(string $nik): array
{
    return ModelUjiKueriEnkripsi::query()->where('nik_index', indexKueriEnkripsi($nik))->pluck('id')->all();
}

/**
 * Semua yang dikirim ke database selama $aksi, juga yang gagal. DB::getQueryLog() melewatkan yang gagal.
 *
 * @return array{list<string>, ?Throwable}
 */
function kirimanKueriEnkripsi(Closure $aksi): array
{
    $kiriman = [];
    $galat = null;
    DB::connection()->beforeExecuting(function (string $sql, array $isian) use (&$kiriman) {
        $kiriman[] = $sql.' '.json_encode($isian);
    });

    try {
        $aksi();
    } catch (Throwable $galat) {
    }

    return [$kiriman, $galat];
}

beforeEach(function () {
    DB::statement('create table uji_kantor_enkripsi (id bigserial primary key, nik text)');
    DB::statement(<<<'SQL'
        create table uji_kueri_enkripsi (id bigserial primary key, kantor_id bigint, nama text, nik text, nik_index text unique,
            jumlah int not null default 5, created_at timestamptz, updated_at timestamptz,
            constraint uji_kueri_enkripsi_nik_pasangan check ((nik is null) = (nik_index is null)),
            constraint uji_kueri_enkripsi_nik_sandi check (nik ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'))
        SQL);
});

it('menolak kolom terenkripsi di query sebelum apa pun dikirim', function (Closure $aksi) {
    ModelUjiKueriEnkripsi::create(['nama' => 'Lama', 'nik' => NIK_LAIN_KUERI_ENKRIPSI]);
    $semula = DB::table('uji_kueri_enkripsi')->get()->all();
    [$kiriman, $galat] = kirimanKueriEnkripsi(fn () => $aksi(ModelUjiKueriEnkripsi::query()));

    expect($kiriman)->toBe([])
        ->and($galat)->toBeInstanceOf(LogicException::class)
        ->and($galat->getMessage())->toContain('Kolom nik ')->toContain('whereEncrypted()')->toContain('save()')->not->toContain('9971')
        ->and(DB::table('uji_kueri_enkripsi')->get()->all())->toEqual($semula);
})->with([
    'where' => fn (Builder $q) => $q->where('nik', NIK_KUERI_ENKRIPSI)->get(),
    'where dengan operator' => fn (Builder $q) => $q->where('nik', 'like', '9971%')->get(),
    'where berisi array' => fn (Builder $q) => $q->where(['nama' => 'x', 'nik' => NIK_KUERI_ENKRIPSI])->first(),
    'berawalan tabel' => fn (Builder $q) => $q->where('uji_kueri_enkripsi.nik', NIK_KUERI_ENKRIPSI)->count(),
    'alias' => fn (Builder $q) => $q->from('uji_kueri_enkripsi as u')->where('u.nik', NIK_KUERI_ENKRIPSI)->exists(),
    'huruf besar' => fn (Builder $q) => $q->where('NIK', NIK_KUERI_ENKRIPSI)->get(),
    'bergaya JSON' => fn (Builder $q) => $q->where('nik->x', NIK_KUERI_ENKRIPSI)->get(),
    'bersarang' => fn (Builder $q) => $q->where(fn ($q) => $q->where('nama', 'x')->orWhere(fn ($q) => $q->where('nik', NIK_KUERI_ENKRIPSI)))->get(),
    'orWhere' => fn (Builder $q) => $q->where('nama', 'x')->orWhere('nik', NIK_KUERI_ENKRIPSI)->pluck('id'),
    'whereNot' => fn (Builder $q) => $q->whereNot('nik', NIK_KUERI_ENKRIPSI)->get(),
    'whereNot berisi array' => fn (Builder $q) => $q->whereNot(['nik' => NIK_KUERI_ENKRIPSI])->get(),
    'whereIn' => fn (Builder $q) => $q->whereIn('nik', [NIK_KUERI_ENKRIPSI])->get(),
    'whereNotIn' => fn (Builder $q) => $q->whereNotIn('nik', [NIK_KUERI_ENKRIPSI])->paginate(),
    'whereIntegerInRaw' => fn (Builder $q) => $q->whereIntegerInRaw('nik', [(int) NIK_KUERI_ENKRIPSI])->get(),
    'whereBetween' => fn (Builder $q) => $q->whereBetween('nik', [NIK_KUERI_ENKRIPSI, NIK_LAIN_KUERI_ENKRIPSI])->get(),
    'whereLike' => fn (Builder $q) => $q->whereLike('nik', NIK_KUERI_ENKRIPSI)->get(),
    'whereAny' => fn (Builder $q) => $q->whereAny(['nama', 'nik'], NIK_KUERI_ENKRIPSI)->get(),
    'whereAll' => fn (Builder $q) => $q->whereAll(['nama', 'nik'], NIK_KUERI_ENKRIPSI)->get(),
    'whereNone' => fn (Builder $q) => $q->whereNone(['nama', 'nik'], NIK_KUERI_ENKRIPSI)->get(),
    'whereNik' => fn (Builder $q) => $q->whereNik(NIK_KUERI_ENKRIPSI)->get(),
    'whereDate' => fn (Builder $q) => $q->whereDate('nik', NIK_KUERI_ENKRIPSI)->get(),
    'whereRowValues' => fn (Builder $q) => $q->whereRowValues(['nama', 'nik'], '=', ['x', NIK_KUERI_ENKRIPSI])->get(),
    'whereValueBetween' => fn (Builder $q) => $q->whereValueBetween(NIK_KUERI_ENKRIPSI, ['nama', 'nik'])->get(),
    'whereColumn' => fn (Builder $q) => $q->whereColumn('nama', 'nik')->get(),
    'where berisi subquery' => fn (Builder $q) => $q->where('nik', fn ($q) => $q->selectRaw("'x'"))->get(),
    'whereExists' => fn (Builder $q) => $q->whereExists(fn ($q) => $q->from('uji_kantor_enkripsi')->where('uji_kueri_enkripsi.nik', NIK_KUERI_ENKRIPSI))->get(),
    'subquery dari closure' => fn (Builder $q) => $q->whereIn('id', fn ($q) => $q->select('id')->from('uji_kueri_enkripsi')->where('nik', NIK_KUERI_ENKRIPSI))->get(),
    'subquery dari model' => fn (Builder $q) => $q->whereIn('id', ModelUjiKueriEnkripsi::query()->select('id')->where('nik', NIK_KUERI_ENKRIPSI))->get(),
    'nik polos di kolom index' => fn (Builder $q) => $q->where('nik_index', NIK_KUERI_ENKRIPSI)->get(),
    'nik polos di whereIn kolom index' => fn (Builder $q) => $q->whereIn('nik_index', [indexKueriEnkripsi(NIK_KUERI_ENKRIPSI), NIK_KUERI_ENKRIPSI])->get(),
    'having' => fn (Builder $q) => $q->groupBy('id')->having('nik', NIK_KUERI_ENKRIPSI)->get(),
    'inOrderOf' => fn (Builder $q) => $q->inOrderOf('nik', [NIK_KUERI_ENKRIPSI])->get(),
    'inOrderOf setelah union' => fn (Builder $q) => $q->union(ModelUjiKueriEnkripsi::query())->inOrderOf('nik', [NIK_KUERI_ENKRIPSI])->get(),
    'having bersarang' => fn (Builder $q) => $q->groupBy('id')->having(fn ($q) => $q->having('nik', NIK_KUERI_ENKRIPSI))->get(),
    'join' => fn (Builder $q) => $q->join('uji_kantor_enkripsi', fn ($j) => $j->on('kantor_id', 'uji_kantor_enkripsi.id')->where('uji_kueri_enkripsi.nik', NIK_KUERI_ENKRIPSI))->get(),
    'union' => fn (Builder $q) => $q->union(ModelUjiKueriEnkripsi::query()->where('nik', NIK_KUERI_ENKRIPSI))->get(),
    'beforeQuery' => fn (Builder $q) => $q->toBase()->beforeQuery(fn ($q) => $q->where('nik', NIK_KUERI_ENKRIPSI))->delete(),
    'toBase' => fn (Builder $q) => $q->toBase()->where('nik', NIK_KUERI_ENKRIPSI)->get(),
    'cursor' => fn (Builder $q) => $q->where('nik', NIK_KUERI_ENKRIPSI)->cursor()->all(),
    'firstWhere' => fn (Builder $q) => $q->firstWhere('nik', NIK_KUERI_ENKRIPSI),
    'whereHas dari model lain' => fn () => ModelUjiKantorEnkripsi::query()->whereHas('pegawai', fn ($q) => $q->where('nik', NIK_KUERI_ENKRIPSI))->get(),
    'withCount dari model lain' => fn () => ModelUjiKantorEnkripsi::query()->withCount(['pegawai' => fn ($q) => $q->where('nik', NIK_KUERI_ENKRIPSI)])->get(),
    'relasi' => fn () => new ModelUjiKantorEnkripsi(['id' => 1])->pegawai()->firstOrCreate(['nik' => NIK_KUERI_ENKRIPSI]),
    'firstOrNew' => fn (Builder $q) => $q->firstOrNew(['nik' => NIK_KUERI_ENKRIPSI]),
    'firstOrCreate' => fn (Builder $q) => $q->firstOrCreate(['nik' => NIK_KUERI_ENKRIPSI], ['nama' => 'Baru']),
    'updateOrCreate' => fn (Builder $q) => $q->updateOrCreate(['nik' => NIK_LAIN_KUERI_ENKRIPSI], ['nama' => 'Baru']),
    'incrementOrCreate' => fn (Builder $q) => $q->incrementOrCreate(['nik' => NIK_KUERI_ENKRIPSI], 'jumlah'),
    'updateOrInsert' => fn (Builder $q) => $q->updateOrInsert(['nik' => NIK_KUERI_ENKRIPSI], ['nama' => 'Baru']),
    'delete' => fn (Builder $q) => $q->where('nik', NIK_LAIN_KUERI_ENKRIPSI)->delete(),
    'update' => fn (Builder $q) => $q->update(['nik' => NIK_KUERI_ENKRIPSI]),
    'update berawalan tabel' => fn (Builder $q) => $q->update(['uji_kueri_enkripsi.nik' => NIK_KUERI_ENKRIPSI]),
    'update bergaya JSON' => fn (Builder $q) => $q->update(['nik->x' => NIK_KUERI_ENKRIPSI]),
    'update dengan SQL' => fn (Builder $q) => $q->update(['nik' => DB::raw('nama')]),
    'update ke null' => fn (Builder $q) => $q->update(['nik' => null]),
    'update index saja' => fn (Builder $q) => $q->update(['nik_index' => indexKueriEnkripsi(NIK_KUERI_ENKRIPSI)]),
    'update ciphertext tanpa index' => fn (Builder $q) => $q->update(['nik' => new PiiCipher()->encrypt(NIK_KUERI_ENKRIPSI)]),
    'update polos dengan index yang benar' => fn (Builder $q) => $q->update(['nik' => NIK_KUERI_ENKRIPSI, 'nik_index' => indexKueriEnkripsi(NIK_KUERI_ENKRIPSI)]),
    'update dengan index polos' => fn (Builder $q) => $q->update(['nik' => new PiiCipher()->encrypt(NIK_KUERI_ENKRIPSI), 'nik_index' => NIK_KUERI_ENKRIPSI]),
    'updateFrom' => fn (Builder $q) => $q->updateFrom(['nik' => NIK_KUERI_ENKRIPSI]),
    'updateReturning' => fn (Builder $q) => $q->toBase()->updateReturning(['nik' => NIK_KUERI_ENKRIPSI], ['id']),
    'increment lewat query' => fn (Builder $q) => $q->increment('jumlah', 1, ['nik' => NIK_KUERI_ENKRIPSI]),
    'increment mengosongkan lewat query' => fn (Builder $q) => $q->increment('jumlah', 1, ['nik' => null]),
    'increment di model yang belum disimpan' => fn () => new ModelUjiKueriEnkripsi()->increment('jumlah', 1, ['nik' => NIK_KUERI_ENKRIPSI]),
    'decrementEach di model yang belum disimpan' => fn () => new ModelUjiKueriEnkripsi()->decrementEach(['jumlah' => 1], ['nik' => NIK_KUERI_ENKRIPSI]),
    'insert' => fn (Builder $q) => $q->insert(['nik' => NIK_KUERI_ENKRIPSI]),
    'insert di baris kedua' => fn (Builder $q) => $q->insert([['nama' => 'x', 'nik' => null], ['nama' => 'y', 'nik' => NIK_KUERI_ENKRIPSI]]),
    'insertGetId' => fn (Builder $q) => $q->insertGetId(['nik' => NIK_KUERI_ENKRIPSI]),
    'insertOrIgnore' => fn (Builder $q) => $q->insertOrIgnore(['nik' => NIK_KUERI_ENKRIPSI]),
    'insertOrIgnoreReturning' => fn (Builder $q) => $q->insertOrIgnoreReturning(['nik' => NIK_KUERI_ENKRIPSI]),
    'insertReturning' => fn (Builder $q) => $q->insertReturning(['nik' => NIK_KUERI_ENKRIPSI], ['id']),
    'insertReturning di baris kedua' => fn (Builder $q) => $q->insertReturning([['nama' => 'x', 'nik' => null], ['nama' => 'y', 'nik' => NIK_KUERI_ENKRIPSI]], ['id']),
    'upsert' => fn (Builder $q) => $q->upsert([['id' => 1, 'nik' => NIK_KUERI_ENKRIPSI]], ['id'], ['nama']),
    'upsert di nilai pengganti' => fn (Builder $q) => $q->upsert([['id' => 1, 'nama' => 'x']], ['id'], ['nik' => NIK_KUERI_ENKRIPSI]),
    'upsert ciphertext tanpa mengganti index' => fn (Builder $q) => $q->upsert($q->fillForInsert([['id' => 1, 'nik' => NIK_KUERI_ENKRIPSI]]), ['id'], ['nik']),
]);

it('tetap mengizinkan pemeriksaan kosong dan query yang tidak menyebut nilainya', function () {
    $kantor = ModelUjiKantorEnkripsi::create(['nik' => 'cocok']);
    $isi = ModelUjiKueriEnkripsi::create(['nik' => NIK_KUERI_ENKRIPSI, 'kantor_id' => $kantor->id])->id;
    $kosong = ModelUjiKueriEnkripsi::create(['nama' => 'Tanpa NIK'])->id;
    $id = fn (Closure $saring) => ModelUjiKueriEnkripsi::query()->tap($saring)->orderBy('id')->pluck('id')->all();

    expect($id(fn (Builder $q) => $q->whereNull('nik')))->toBe([$kosong])
        ->and($id(fn (Builder $q) => $q->whereNotNull('nik')))->toBe([$isi])
        ->and($id(fn (Builder $q) => $q->where('nik', null)))->toBe([$kosong])
        ->and($id(fn (Builder $q) => $q->where('nik', '!=', null)))->toBe([$isi])
        ->and($id(fn (Builder $q) => $q->where(['nama' => 'Tanpa NIK', 'nik' => null])))->toBe([$kosong])
        ->and($id(fn (Builder $q) => $q->where(fn ($q) => $q->whereNull('uji_kueri_enkripsi.nik')->orWhereNotNull('nik'))))->toBe([$isi, $kosong])
        ->and($id(fn (Builder $q) => $q->whereIn('nik_index', ModelUjiKueriEnkripsi::query()->select('nik_index')->whereNotNull('nik'))))->toBe([$isi])
        // Teksnya sama dengan nama kolom, tetapi sebagai nilai.
        ->and($id(fn (Builder $q) => $q->where('nama', 'nik')))->toBe([])
        // Kolom milik model lain yang kebetulan bernama sama.
        ->and($id(fn (Builder $q) => $q->whereHas('kantor', fn ($q) => $q->where('nik', 'cocok'))))->toBe([$isi])
        ->and(ModelUjiKueriEnkripsi::query()->whereKey($isi)->value('nik'))->toBe(NIK_KUERI_ENKRIPSI);
});

it('tetap bisa menyimpan lewat model dengan cara apa pun', function (Closure $simpan) {
    $simpan();

    expect(cariKueriEnkripsi(NIK_KUERI_ENKRIPSI))->toHaveCount(1)
        ->and(ModelUjiKueriEnkripsi::query()->whereNotNull('nik')->sole()->nik)->toBe(NIK_KUERI_ENKRIPSI);
})->with([
    'create' => fn () => ModelUjiKueriEnkripsi::create(['nik' => NIK_KUERI_ENKRIPSI]),
    'saveOrIgnore' => fn () => new ModelUjiKueriEnkripsi(['nik' => NIK_KUERI_ENKRIPSI])->saveOrIgnore(),
    'fillAndInsert' => fn () => ModelUjiKueriEnkripsi::query()->fillAndInsert([['nik' => NIK_KUERI_ENKRIPSI], ['nik' => null]]),
    'fillAndInsertOrIgnore' => fn () => ModelUjiKueriEnkripsi::query()->fillAndInsertOrIgnore([['nik' => NIK_KUERI_ENKRIPSI]]),
    'fillAndInsertGetId' => fn () => ModelUjiKueriEnkripsi::query()->fillAndInsertGetId(['nik' => NIK_KUERI_ENKRIPSI]),
    'upsert setelah fillForInsert' => function () {
        $id = ModelUjiKueriEnkripsi::create(['nik' => NIK_LAIN_KUERI_ENKRIPSI])->id;
        ModelUjiKueriEnkripsi::query()->upsert(ModelUjiKueriEnkripsi::query()->fillForInsert([['id' => $id, 'nik' => NIK_KUERI_ENKRIPSI]]), ['id']);
    },
    'createOrFirst dengan nik di isian kedua' => fn () => ModelUjiKueriEnkripsi::query()->createOrFirst(['nama' => 'x'], ['nik' => NIK_KUERI_ENKRIPSI]),
    'updateOrCreate dengan nik di isian kedua' => function () {
        ModelUjiKueriEnkripsi::create(['nama' => 'x']);
        ModelUjiKueriEnkripsi::query()->updateOrCreate(['nama' => 'x', 'nik' => null], ['nik' => NIK_KUERI_ENKRIPSI]);
    },
    'nilai bawaan null di $attributes' => function () {
        ModelUjiKueriEnkripsi::query()->newModelInstance()->setRawAttributes(['nik' => null])->save();
        ModelUjiKueriEnkripsi::create(['nik' => NIK_KUERI_ENKRIPSI]);
    },
    // Hanya index-nya yang berubah, karena nomornya sama.
    'nomor yang sama setelah kunci index diganti' => function () {
        $model = ModelUjiKueriEnkripsi::create(['nik' => NIK_KUERI_ENKRIPSI]);
        config(['pii.index_key' => 'base64:'.base64_encode(random_bytes(32))]);
        $model->update(['nik' => NIK_KUERI_ENKRIPSI]);
    },
]);

it('tidak ikut mengirim nik saat kolom lain diubah', function () {
    $model = ModelUjiKueriEnkripsi::create(['nik' => NIK_KUERI_ENKRIPSI]);
    [$kiriman, $galat] = kirimanKueriEnkripsi(fn () => $model->update(['nama' => 'Baru']));

    expect($galat)->toBeNull()->and($kiriman)->toHaveCount(1)->and($kiriman[0])->toContain('"nama"')->not->toContain('nik');
});

it('tetap menyimpan dan mengubah model yang membaca ulang kolomnya', function () {
    [$kiriman, $galat] = kirimanKueriEnkripsi(function () {
        $model = ModelUjiKueriEnkripsiSegar::create(['nik' => NIK_LAIN_KUERI_ENKRIPSI]);
        expect($model->jumlah)->toBe(5);
        $model->update(['nik' => NIK_KUERI_ENKRIPSI]);
        expect($model->nik)->toBe(NIK_KUERI_ENKRIPSI);
    });

    expect($galat)->toBeNull()
        ->and($kiriman)->toHaveCount(2)
        ->and($kiriman[0])->toStartWith('insert into')->toContain('returning "id", "jumlah"')->not->toContain('9971')
        ->and($kiriman[1])->toStartWith('update')->toContain('returning "jumlah"')->not->toContain('9971')
        ->and(cariKueriEnkripsi(NIK_KUERI_ENKRIPSI))->toHaveCount(1)
        ->and(cariKueriEnkripsi(NIK_LAIN_KUERI_ENKRIPSI))->toBe([]);
});

it('menutup semua method Laravel yang menulis nilai', function () {
    $method = array_filter(
        new ReflectionClass(QueryBuilder::class)->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $satu) => preg_match('/^(insert|update|upsert)/', $satu->name) === 1,
    );
    $terbuka = array_filter($method, fn (ReflectionMethod $satu) => new ReflectionMethod(EncryptedQueryBuilder::class, $satu->name)->class !== EncryptedQueryBuilder::class);

    // Yang tersisa memakai method di atas, atau hanya menyalin dari query lain. Method baru dari Laravel perlu diperiksa di sini.
    expect(array_values(array_column($terbuka, 'name')))->toBe(['insertUsing', 'insertOrIgnoreUsing', 'updateOrInsert']);
});

it('tidak memperlihatkan nilai di jejak galat milik app/', function (Closure $aksi) {
    // php.ini produksi sudah membuang argumen; dinyalakan supaya jejaknya benar-benar teruji.
    $semula = ini_set('zend.exception_ignore_args', '0');
    [, $galat] = kirimanKueriEnkripsi($aksi);
    ini_set('zend.exception_ignore_args', (string) $semula);

    $jejak = array_filter($galat->getTrace(), fn (array $baris) => str_starts_with($baris['class'] ?? '', 'App\\'));
    $argumen = array_filter(array_merge(...array_column($jejak, 'args')), fn (mixed $satu) => ! $satu instanceof QueryBuilder && ! $satu instanceof Closure);

    expect($argumen)->not->toBeEmpty()->and(print_r($argumen, true))->not->toContain(NIK_KUERI_ENKRIPSI);
})->with([
    'mencari' => fn () => ModelUjiKueriEnkripsi::query()->where('nik', NIK_KUERI_ENKRIPSI)->get(),
    'mengubah' => fn () => ModelUjiKueriEnkripsi::query()->update(['nik' => NIK_KUERI_ENKRIPSI]),
    'memasukkan' => fn () => ModelUjiKueriEnkripsi::query()->insert([['nik' => NIK_KUERI_ENKRIPSI]]),
    'mengubah dengan returning' => fn () => ModelUjiKueriEnkripsi::query()->toBase()->updateReturning(['nik' => NIK_KUERI_ENKRIPSI]),
    'memasukkan dengan returning' => fn () => ModelUjiKueriEnkripsi::query()->insertReturning([['nik' => NIK_KUERI_ENKRIPSI]]),
    'increment' => fn () => new ModelUjiKueriEnkripsi()->increment('jumlah', 1, ['nik' => NIK_KUERI_ENKRIPSI]),
]);
