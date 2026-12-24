<?php

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Contracts\Auditable;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_CARI_ENKRIPSI = '9971074507900009';
const NIK_LAIN_CARI_ENKRIPSI = '9971074507900010';

class ModelUjiCariEnkripsiTanpaAudit extends Model
{
    use HasEncryptedColumns, SoftDeletes;

    protected $table = 'uji_cari_enkripsi';

    protected $guarded = [];

    protected $hidden = ['nik'];

    protected function casts(): array
    {
        return ['nik' => EncryptedColumn::of(SensitiveValue::Nik)];
    }

    public function atasan(): BelongsTo
    {
        return $this->belongsTo(self::class, 'atasan_id');
    }
}

class ModelUjiCariEnkripsi extends ModelUjiCariEnkripsiTanpaAudit implements Auditable
{
    use AuditsSafely;

    /** Hanya `nama` yang benar. Sisanya sengaja salah dimasukkan. */
    public array $auditInclude = ['nama', 'nik', 'nik_index'];
}

beforeEach(function () {
    DB::statement(<<<'SQL'
        create table uji_cari_enkripsi (id bigserial primary key, atasan_id bigint, nama text, nik text, nik_index text unique,
            jumlah int not null default 5, created_at timestamptz, updated_at timestamptz, deleted_at timestamptz)
        SQL);
});

it('menemukan data walau diketik berbeda, tanpa mengirim nomornya ke database', function (string $ketikan) {
    $dicari = ModelUjiCariEnkripsi::create(['nama' => 'Dicari', 'nik' => NIK_CARI_ENKRIPSI]);
    ModelUjiCariEnkripsi::create(['nama' => 'Lain', 'nik' => NIK_LAIN_CARI_ENKRIPSI]);
    ModelUjiCariEnkripsi::create(['nama' => 'Tanpa NIK']);
    $terkirim = [];
    DB::connection()->beforeExecuting(function (string $sql, array $isian) use (&$terkirim) {
        $terkirim[] = $sql.json_encode($isian);
    });

    expect(ModelUjiCariEnkripsi::whereEncrypted('nik', $ketikan)->pluck('id')->all())->toBe([$dicari->id])
        ->and(ModelUjiCariEnkripsi::query()->where('nama', 'Lain')->whereEncrypted('nik', $ketikan)->count())->toBe(0)
        ->and($terkirim)->toHaveCount(2)
        ->and(implode($terkirim))->toContain('nik_index')->not->toContain($ketikan)
        ->and(implode($terkirim))->not->toContain(NIK_CARI_ENKRIPSI);
})->with([
    'persis' => NIK_CARI_ENKRIPSI,
    'spasi' => ' 997107 450790 0009 ',
    'titik' => '99.7107.450790.0009',
    'tanda hubung' => '997107-450790-0009',
    'NBSP' => "997107\u{A0}4507900009",
]);

it('menghasilkan nol baris untuk masukan kosong, salah format, dan nomor yang tidak ada', function (mixed $masukan) {
    ModelUjiCariEnkripsi::create(['nama' => 'Dicari', 'nik' => NIK_CARI_ENKRIPSI]);
    $tanpa = ModelUjiCariEnkripsi::create(['nama' => 'Tanpa NIK']);

    expect(ModelUjiCariEnkripsi::whereEncrypted('nik', $masukan)->count())->toBe(0)
        ->and(ModelUjiCariEnkripsi::query()->where('nama', 'Tanpa NIK')
            ->orWhere(fn ($query) => $query->whereEncrypted('nik', $masukan))->pluck('id')->all())->toBe([$tanpa->id]);
})->with([
    'null' => null,
    'teks kosong' => '',
    'hanya pemisah' => " -\u{A0}",
    'kurang satu angka' => '997107450790000',
    'kelebihan satu angka' => '99710745079000090',
    'huruf' => '997107450790000A',
    'bilangan' => 9971074507900009,
    'array dari request' => [[NIK_CARI_ENKRIPSI]],
    'bukan UTF-8' => "\xFF",
    'pola' => '%',
    'nomor yang tidak ada' => NIK_LAIN_CARI_ENKRIPSI,
]);

it('tidak berbalik menjadi semua baris bila masukan kosong atau salah format disangkal', function (string $masukan) {
    ModelUjiCariEnkripsi::create(['nik' => NIK_CARI_ENKRIPSI]);

    expect(ModelUjiCariEnkripsi::query()->whereNot(fn ($query) => $query->whereEncrypted('nik', $masukan))->count())->toBe(0);
})->with(['kosong' => '', 'salah format' => '9971']);

it('menemukan nomor ganda sebelum disimpan', function () {
    $lama = ModelUjiCariEnkripsi::create(['nik' => NIK_CARI_ENKRIPSI]);
    $ganda = fn (?int $selain) => ModelUjiCariEnkripsi::whereEncrypted('nik', '997107 450790 0009')->whereKeyNot($selain ?? 0)->exists();

    expect($ganda(null))->toBeTrue()
        // Mengubah data itu sendiri bukan nomor ganda.
        ->and($ganda($lama->id))->toBeFalse()
        ->and(ModelUjiCariEnkripsi::whereEncrypted('nik', NIK_LAIN_CARI_ENKRIPSI)->exists())->toBeFalse();
});

it('bisa mencari lewat relasi dan join', function () {
    $atasan = ModelUjiCariEnkripsi::create(['nik' => NIK_CARI_ENKRIPSI]);
    $bawahan = ModelUjiCariEnkripsi::create(['nik' => NIK_LAIN_CARI_ENKRIPSI, 'atasan_id' => $atasan->id]);
    $cari = fn (string $nik) => ModelUjiCariEnkripsi::query()->whereHas('atasan', fn ($query) => $query->whereEncrypted('nik', $nik))->pluck('id')->all();

    expect($cari(NIK_CARI_ENKRIPSI))->toBe([$bawahan->id])->and($cari(NIK_LAIN_CARI_ENKRIPSI))->toBe([])
        ->and(ModelUjiCariEnkripsi::query()->join('uji_cari_enkripsi as a', 'a.id', 'uji_cari_enkripsi.atasan_id')
            ->whereEncrypted('nik', NIK_LAIN_CARI_ENKRIPSI)->value('uji_cari_enkripsi.id'))->toBe($bawahan->id);
});

it('menolak mencari di kolom yang tidak terenkripsi, tanpa mengulang masukannya', function (string $kolom) {
    // Kedua masukan bisa tertukar, jadi nama kolomnya juga tidak diulang.
    expect(fn () => ModelUjiCariEnkripsi::whereEncrypted($kolom, 'nik'))->toThrow(fn (LogicException $galat) => expect($galat->getMessage())
        ->toContain('ModelUjiCariEnkripsi')->toContain('Kolom terenkripsinya: nik')->not->toContain($kolom));
})->with(['tertukar' => NIK_CARI_ENKRIPSI, 'kolom biasa' => 'nama', 'kolom index' => 'nik_index']);

it('memperbarui index saat nik ikut diubah lewat increment() dan sejenisnya', function (Closure $ubah, int $jumlah, string $class) {
    $lain = ModelUjiCariEnkripsi::create(['nama' => 'Lain']);
    $model = $class::create(['nik' => NIK_CARI_ENKRIPSI])->fresh();
    $cari = fn (string $nik) => ModelUjiCariEnkripsi::whereEncrypted('nik', $nik)->pluck('id')->all();

    $ubah($model, ['nik' => ' 997107-450790.0010 ']);
    expect($cari(NIK_LAIN_CARI_ENKRIPSI))->toBe([$model->id])
        ->and($cari(NIK_CARI_ENKRIPSI))->toBe([])
        ->and([$model->nik, $model->fresh()->nik, $model->fresh()->jumlah])->toBe([NIK_LAIN_CARI_ENKRIPSI, NIK_LAIN_CARI_ENKRIPSI, $jumlah])
        ->and($lain->fresh()->getAttributes())->toMatchArray(['nik' => null, 'nik_index' => null, 'jumlah' => 5]);

    $ubah($model, ['nik' => null]);
    expect(DB::table('uji_cari_enkripsi')->whereNotNull('nik')->orWhereNotNull('nik_index')->count())->toBe(0);
})->with([
    'increment' => [fn (Model $m, array $tambahan) => $m->increment('jumlah', 2, $tambahan), 7],
    'decrement' => [fn (Model $m, array $tambahan) => $m->decrement('jumlah', 2, $tambahan), 3],
    'incrementEach' => [fn (Model $m, array $tambahan) => $m->incrementEach(['jumlah' => 2], $tambahan), 7],
    'decrementEach' => [fn (Model $m, array $tambahan) => $m->decrementEach(['jumlah' => 2], $tambahan), 3],
    'incrementQuietly' => [fn (Model $m, array $tambahan) => $m->incrementQuietly('jumlah', 2, $tambahan), 7],
])->with(['diaudit' => ModelUjiCariEnkripsi::class, 'tanpa audit' => ModelUjiCariEnkripsiTanpaAudit::class]);

it('tidak menulis dan mencatat apa pun saat save() setelah increment()', function () {
    $model = ModelUjiCariEnkripsi::create(['nik' => NIK_CARI_ENKRIPSI])->fresh();
    $model->increment('jumlah', 1, ['nik' => NIK_LAIN_CARI_ENKRIPSI]);
    $semula = DB::table('uji_cari_enkripsi')->get()->all();
    $model->save();

    expect($model->isDirty())->toBeFalse()
        ->and(DB::table('uji_cari_enkripsi')->get()->all())->toEqual($semula)
        ->and(DB::table('audits')->count())->toBe(2);
});

it('menyimpan index dari nik yang dikirim increment(), walau listener mengubah modelnya', function () {
    $model = ModelUjiCariEnkripsiTanpaAudit::create(['nama' => 'Uji']);
    ModelUjiCariEnkripsiTanpaAudit::updating(fn (Model $m) => $m->nik = NIK_LAIN_CARI_ENKRIPSI);
    $model->increment('jumlah', 1, ['nik' => NIK_CARI_ENKRIPSI]);

    expect(ModelUjiCariEnkripsiTanpaAudit::whereEncrypted('nik', NIK_CARI_ENKRIPSI)->sole()->nik)->toBe(NIK_CARI_ENKRIPSI);
});

it('menolak createOrFirst() dengan nik sebagai pencari sebelum ada yang tersimpan', function (string $nik) {
    ModelUjiCariEnkripsi::create(['nik' => NIK_CARI_ENKRIPSI]);

    expect(fn () => ModelUjiCariEnkripsi::query()->createOrFirst(['nik' => $nik]))->toThrow(fn (LogicException $galat) => expect($galat->getMessage())
        ->toContain('Kolom nik terenkripsi')->toContain('whereEncrypted()')->not->toContain('9971'))
        ->and(DB::table('uji_cari_enkripsi')->count())->toBe(1)
        // Sebagai isian biasa tetap boleh.
        ->and(ModelUjiCariEnkripsi::query()->createOrFirst(['nama' => 'Baru'], ['nik' => NIK_LAIN_CARI_ENKRIPSI])->nik)->toBe(NIK_LAIN_CARI_ENKRIPSI);
})->with(['sudah ada' => NIK_CARI_ENKRIPSI, 'belum ada' => NIK_LAIN_CARI_ENKRIPSI]);

it('tidak meninggalkan nilai, ciphertext, atau index di audits untuk kejadian mana pun', function () {
    $rahasia = [NIK_CARI_ENKRIPSI, NIK_LAIN_CARI_ENKRIPSI];
    $catat = function () use (&$rahasia) {
        $baris = DB::table('uji_cari_enkripsi')->sole();
        array_push($rahasia, $baris->nik, $baris->nik_index);
    };

    $model = ModelUjiCariEnkripsi::create(['nama' => 'Uji', 'nik' => NIK_CARI_ENKRIPSI]);
    $catat();
    $model->update(['nik' => NIK_LAIN_CARI_ENKRIPSI]);
    $catat();
    $model->delete();
    $model->restore();
    $model->increment('jumlah', 1, ['nik' => NIK_CARI_ENKRIPSI]);
    $catat();
    $model->decrementEach(['jumlah' => 1], ['nik' => NIK_LAIN_CARI_ENKRIPSI]);
    $catat();
    $model->recordAuditEvent('nik_dilihat');
    $model->forceDelete();

    $audits = DB::table('audits')->orderBy('id')->get();
    $teks = json_encode($audits, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $nilai = $audits->flatMap(fn (stdClass $baris) => [json_decode($baris->old_values, true), json_decode($baris->new_values, true)]);

    expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'deleted', 'restored', 'updated', 'updated', 'nik_dilihat', 'deleted'])
        ->and($rahasia)->toHaveCount(10)->not->toContain(null)
        ->and(array_values(array_filter($rahasia, fn (string $satu) => str_contains($teks, $satu))))->toBe([])
        // Keduanya sengaja masuk $auditInclude. Tanpa ini, tes juga lulus bila kolomnya tidak tercatat sama sekali.
        ->and($nilai->pluck('nik')->filter()->countBy()->all())->toBe(['[BERUBAH]' => 9])
        ->and($nilai->pluck('nik_index')->filter()->unique()->values()->all())->toBe(['[BERUBAH]']);
});
