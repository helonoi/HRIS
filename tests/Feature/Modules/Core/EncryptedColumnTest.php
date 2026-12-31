<?php

use App\Models\User;
use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Core\Encryption\PiiDecryptionFailed;
use App\Modules\Core\Encryption\PiiKeys;
use App\Modules\Core\Models\File;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Contracts\Auditable;
use Symfony\Component\Finder\Finder;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_KOLOM_ENKRIPSI = '9971064506900007';
const NIK_LAIN_KOLOM_ENKRIPSI = '9971064506900008';

class ModelUjiKolomEnkripsi extends Model implements Auditable
{
    use AuditsSafely, HasEncryptedColumns;

    protected $table = 'uji_kolom_enkripsi';

    protected $guarded = [];

    protected $hidden = ['nik'];

    /** Hanya `nama` yang benar. Sisanya sengaja salah dimasukkan. */
    public array $auditInclude = ['nama', 'nik', 'nik_index'];

    protected function casts(): array
    {
        return ['nik' => EncryptedColumn::of(SensitiveValue::Nik)];
    }
}

class ModelUjiLupaHidden extends ModelUjiKolomEnkripsi
{
    protected $hidden = [];
}

class ModelUjiEnkripsiTanpaTrait extends Model
{
    protected $table = 'uji_kolom_enkripsi';

    protected $guarded = [];

    protected $hidden = ['nik'];

    protected $casts = ['nik' => EncryptedColumn::class.':nik'];
}

/** @return array{?string, ?string} Isi kedua kolom langsung dari database. */
function isiKolomEnkripsi(): array
{
    $baris = DB::table('uji_kolom_enkripsi')->sole();

    return [$baris->nik, $baris->nik_index];
}

/** @return list<string> Kesalahan pemakaian kolom terenkripsi di model ini. */
function salahKolomEnkripsi(string $class): array
{
    $model = new $class;
    $salah = [];

    foreach (EncryptedColumn::columnsIn($model->getCasts()) as $kolom) {
        foreach ([$kolom, EncryptedColumn::indexColumn($kolom)] as $nama) {
            if (! in_array($nama, $model->getHidden(), true)) {
                $salah[] = "{$class} tidak menyembunyikan {$nama}";
            }
        }
    }

    return $salah;
}

beforeEach(function () {
    // Contoh untuk tabel sungguhan. CHECK pasangan dipisah, karena CHECK yang hasilnya NULL dianggap lulus.
    DB::statement(<<<'SQL'
        create table uji_kolom_enkripsi (id bigserial primary key, nama text, nik text, nik_index text,
            created_at timestamptz, updated_at timestamptz,
            constraint uji_kolom_enkripsi_nik_pasangan check ((nik is null) = (nik_index is null)),
            constraint uji_kolom_enkripsi_nik_sandi check (nik ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'),
            constraint uji_kolom_enkripsi_nik_index_hex check (nik_index ~ '^[0-9a-f]{64}$'))
        SQL);
});

it('menyimpan ciphertext dan blind index, dan membacanya kembali', function () {
    $model = ModelUjiKolomEnkripsi::create(['nama' => 'Uji', 'nik' => ' 997106-450690.0007 ']);
    [$sandi, $index] = isiKolomEnkripsi();
    $kunci = PiiKeys::load();

    // Ketiga kunci acak berasal dari tests/TestCase.php.
    expect($kunci['previous'])->toHaveCount(1)
        ->and($sandi.$index)->not->toContain(NIK_KOLOM_ENKRIPSI)
        ->and(new Encrypter($kunci['current'], 'aes-256-cbc')->decryptString($sandi))->toBe(NIK_KOLOM_ENKRIPSI)
        ->and($index)->toBe(hash_hmac('sha256', NIK_KOLOM_ENKRIPSI, hash_hmac('sha256', 'nik', $kunci['index'], true)))
        ->and([$model->nik, $model->fresh()->nik])->toBe([NIK_KOLOM_ENKRIPSI, NIK_KOLOM_ENKRIPSI]);
});

it('menghitung index dari nilai yang tersimpan, kecuali NPWP yang selalu dari bentuk 16 digitnya', function (string $kolom, string $jenis, string $nilai, string $untukIndex) {
    // WNA, karena nomornya paling lengkap.
    Employee::factory()->foreigner()->create([$kolom => $nilai]);

    expect(Employee::query()->sole()->{$kolom})->toBe($nilai)
        ->and(DB::table('employees')->value("{$kolom}_index"))->toBe(hash_hmac('sha256', $untukIndex, hash_hmac('sha256', $jenis, PiiKeys::load()['index'], true)));
})->with([
    ['nik', 'nik', NIK_KOLOM_ENKRIPSI, NIK_KOLOM_ENKRIPSI],
    ['bpjs_health_number', 'bpjs_health', '9999988880007', '9999988880007'],
    ['bpjs_employment_number', 'bpjs_employment', 'UJIABC70007', 'UJIABC70007'],
    ['passport_number', 'passport', 'PASUJI0099107', 'PASUJI0099107'],
    ['residence_permit_number', 'residence_permit', 'IZINUJI0099107', 'IZINUJI0099107'],
    ['npwp_number', 'npwp', '999999999111007', '0999999999111007'],
    ['npwp_number', 'npwp', '0999999999111007', '0999999999111007'],
]);

it('tidak menampilkan nilai dan index di toArray() dan toJson()', function () {
    $model = ModelUjiKolomEnkripsi::create(['nama' => 'Uji', 'nik' => NIK_KOLOM_ENKRIPSI]);

    foreach ([$model, $model->fresh()] as $satu) {
        expect($satu->toArray())->toHaveKey('nama')->not->toHaveKeys(['nik'])->not->toHaveKeys(['nik_index'])
            ->and($satu->toJson())->not->toContain('nik');
    }
});

it('menolak menyimpan model yang lupa $hidden, lewat jalur mana pun', function (Closure $simpan) {
    DB::table('uji_kolom_enkripsi')->insert(['nama' => 'Lama']);
    $pesan = 'ModelUjiLupaHidden harus memasukkan kolom nik ke $hidden';

    expect(fn () => $simpan(new ModelUjiLupaHidden(['nama' => 'Baru', 'nik' => NIK_KOLOM_ENKRIPSI])))->toThrow(LogicException::class, $pesan)
        // Juga bila yang diubah kolom lain, dan bila disembunyikan di instance ini saja.
        ->and(fn () => ModelUjiLupaHidden::query()->sole()->makeHidden('nik')->fill(['nama' => 'Baru'])->saveQuietly())->toThrow(LogicException::class, $pesan)
        ->and(DB::table('uji_kolom_enkripsi')->pluck('nama')->all())->toBe(['Lama']);
})->with([
    'save' => fn (Model $m) => $m->save(),
    'saveQuietly' => fn (Model $m) => $m->saveQuietly(),
    'withoutEvents' => fn (Model $m) => Model::withoutEvents(fn () => $m->save()),
    'saveOrIgnore' => fn (Model $m) => $m->saveOrIgnore(),
]);

it('tetap bisa disimpan setelah makeVisible()', function () {
    $model = ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI])->makeVisible('nik');

    expect($model->toArray()['nik'])->toBe(NIK_KOLOM_ENKRIPSI)
        ->and($model->update(['nama' => 'Baru']))->toBeTrue();
});

it('memastikan setiap model di app/ menyembunyikan kolom terenkripsinya', function () {
    // Nama berhuruf besar saja, karena Routes/console.php berjalan begitu dimuat.
    $class = array_map(
        fn (SplFileInfo $file) => 'App\\'.strtr(substr($file->getPathname(), strlen(app_path()) + 1, -4), '/', '\\'),
        iterator_to_array(Finder::create()->files()->in(app_path())->name('/^[A-Z]\w*\.php$/'), false),
    );
    $model = array_filter($class, fn (string $satu) => is_subclass_of($satu, Model::class) && ! new ReflectionClass($satu)->isAbstract());

    expect($model)->toContain(User::class, File::class)
        ->and(array_merge(...array_map(salahKolomEnkripsi(...), array_values($model))))->toBe([])
        // Pemeriksanya sendiri memang menangkap kesalahan.
        ->and(salahKolomEnkripsi(ModelUjiKolomEnkripsi::class))->toBe([])
        ->and(salahKolomEnkripsi(ModelUjiLupaHidden::class))->toBe(['ModelUjiLupaHidden tidak menyembunyikan nik'])
        ->and(salahKolomEnkripsi(ModelUjiEnkripsiTanpaTrait::class))->toBe(['ModelUjiEnkripsiTanpaTrait tidak menyembunyikan nik_index']);
});

it('tidak menganggap nilai yang sama sebagai perubahan', function (string $ketikan) {
    ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    $model = ModelUjiKolomEnkripsi::query()->sole();
    $semula = isiKolomEnkripsi();
    DB::enableQueryLog();

    $model->nik = NIK_LAIN_KOLOM_ENKRIPSI;
    $model->fill(['nik' => $ketikan])->save();

    expect($model->isDirty())->toBeFalse()
        ->and(implode(array_column(DB::getQueryLog(), 'query')))->not->toContain('update')
        ->and(isiKolomEnkripsi())->toBe($semula)
        ->and(DB::table('audits')->count())->toBe(1);
})->with([NIK_KOLOM_ENKRIPSI, 'spasi dan tanda baca' => ' 9971.0645-0690/0007', 'NBSP' => "997106\u{A0}4506900007"]);

it('selalu mengubah dan mengosongkan kedua kolom bersamaan', function (?string $kosong) {
    $model = ModelUjiKolomEnkripsi::create(['nama' => 'Uji', 'nik' => NIK_KOLOM_ENKRIPSI]);
    $lama = isiKolomEnkripsi();

    $model->update(['nik' => NIK_LAIN_KOLOM_ENKRIPSI]);
    $baru = isiKolomEnkripsi();
    expect($baru[0])->not->toBe($lama[0])->and($baru[1])->not->toBe($lama[1])
        ->and($model->fresh()->nik)->toBe(NIK_LAIN_KOLOM_ENKRIPSI);

    $model->update(['nik' => $kosong]);
    expect(isiKolomEnkripsi())->toBe([null, null])->and($model->fresh()->nik)->toBeNull();

    $model->update(['nik' => NIK_KOLOM_ENKRIPSI]);
    expect(isiKolomEnkripsi())->not->toContain(null)->and($model->fresh()->nik)->toBe(NIK_KOLOM_ENKRIPSI);

    // Keduanya sengaja masuk $auditInclude, dan tetap disamarkan.
    $samar = json_encode(['nik' => '[BERUBAH]', 'nik_index' => '[BERUBAH]']);
    expect(DB::table('audits')->where('event', 'updated')->whereRaw('new_values::jsonb = ?::jsonb', [$samar])->count())->toBe(3);
})->with(['null' => null, 'teks kosong' => '', 'hanya pemisah' => ' - ']);

it('menolak mengisi nik_index langsung', function (Closure $isi) {
    $model = ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    $semula = isiKolomEnkripsi();
    $palsu = hash('sha256', 'palsu');

    expect(fn () => $isi($model, $palsu))->toThrow(fn (LogicException $galat) => expect($galat->getMessage())
        ->toContain('nik_index tidak bisa diisi langsung')->not->toContain($palsu))
        ->and(fn () => $isi($model, null))->toThrow(LogicException::class)
        ->and($model->save())->toBeTrue()
        ->and(isiKolomEnkripsi())->toBe($semula);
})->with([
    'atribut' => fn (Model $m, ?string $nilai) => $m->nik_index = $nilai,
    'fill' => fn (Model $m, ?string $nilai) => $m->fill(['nik_index' => $nilai]),
    'forceFill' => fn (Model $m, ?string $nilai) => $m->forceFill(['nik_index' => $nilai]),
    'create' => fn (Model $m, ?string $nilai) => $m::query()->create(['nik_index' => $nilai]),
]);

it('menolak cast di model tanpa trait, saat mengisi maupun membaca', function () {
    ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    $pesan = 'ModelUjiEnkripsiTanpaTrait harus memakai trait '.HasEncryptedColumns::class;

    expect(fn () => new ModelUjiEnkripsiTanpaTrait(['nik' => NIK_KOLOM_ENKRIPSI]))->toThrow(LogicException::class, $pesan)
        ->and(fn () => ModelUjiEnkripsiTanpaTrait::query()->sole()->nik)->toThrow(LogicException::class, $pesan);
});

it('bisa memperbaiki ciphertext yang tidak bisa dibuka lagi', function (?string $baru) {
    ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    DB::table('uji_kolom_enkripsi')->update(['nik' => new Encrypter(random_bytes(32), 'aes-256-cbc')->encryptString(NIK_KOLOM_ENKRIPSI)]);
    $model = ModelUjiKolomEnkripsi::query()->sole();

    expect(fn () => $model->nik)->toThrow(PiiDecryptionFailed::class)
        ->and($model->update(['nik' => $baru]))->toBeTrue()
        ->and($model->fresh()->nik)->toBe($baru);
})->with(['nilai yang sama' => NIK_KOLOM_ENKRIPSI, 'nilai lain' => NIK_LAIN_KOLOM_ENKRIPSI, 'dikosongkan' => null]);

it('menolak nilai salah format tanpa memperlihatkannya', function () {
    // php.ini produksi sudah membuang argumen; dinyalakan supaya jejaknya benar-benar teruji.
    $semula = ini_set('zend.exception_ignore_args', '0');
    $model = ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    $sandi = isiKolomEnkripsi()[0];

    try {
        $model->nik = NIK_LAIN_KOLOM_ENKRIPSI.'0';
    } catch (InvalidSensitiveValue $galat) {
    } finally {
        ini_set('zend.exception_ignore_args', (string) $semula);
    }

    // Hanya jejak milik app/, dan tanpa objek modelnya sendiri.
    $jejak = array_filter($galat->getTrace(), fn (array $baris) => str_starts_with($baris['class'] ?? '', 'App\\'));
    $argumen = array_filter(array_merge(...array_column($jejak, 'args')), fn (mixed $satu) => ! $satu instanceof Model);
    $teks = $galat->getMessage().print_r($argumen, true);

    expect($argumen)->not->toBeEmpty()
        ->and($teks)->not->toContain(NIK_LAIN_KOLOM_ENKRIPSI)->and($teks)->not->toContain($sandi)
        ->and($model->nik)->toBe(NIK_KOLOM_ENKRIPSI);
});

it('menahan nilai polos dan pasangan tidak lengkap di database', function (Closure $isi, string $constraint) {
    ModelUjiKolomEnkripsi::create(['nik' => NIK_KOLOM_ENKRIPSI]);
    $galat = null;

    try {
        // Savepoint, supaya transaksi milik RefreshDatabase tetap bisa dipakai.
        DB::transaction(fn () => DB::table('uji_kolom_enkripsi')->update($isi()));
    } catch (QueryException $galat) {
    }

    expect($galat?->getCode())->toBe('23514')->and($galat->getMessage())->toContain("\"uji_kolom_enkripsi_{$constraint}\"");
})->with([
    'nik polos' => [fn () => ['nik' => NIK_KOLOM_ENKRIPSI], 'nik_sandi'],
    'index polos' => [fn () => ['nik_index' => NIK_KOLOM_ENKRIPSI], 'nik_index_hex'],
    'tanpa index' => [fn () => ['nik_index' => null], 'nik_pasangan'],
    'tanpa nik' => [fn () => ['nik' => null], 'nik_pasangan'],
]);
