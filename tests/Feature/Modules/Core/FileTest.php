<?php

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Models\File;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

const KUNCI_TERBUNGKUS_UJI_FILE = 'kunci-terbungkus-fiktif';

/** Model pemilik buatan. Tidak punya policy sampai pasangPolicyUjiFile() dipanggil. */
final class PemilikUjiFile extends Model {}

/** Policy pemilik buatan, dengan jawaban yang ditentukan tiap tes. */
class PolicyUjiFile
{
    public function __construct(private readonly Closure $jawaban) {}

    public function openFile(User $user, File $file): mixed
    {
        return ($this->jawaban)($user, $file);
    }
}

function pasangPolicyUjiFile(object $policy, string $pemilik = PemilikUjiFile::class): void
{
    app()->instance('policy-uji-file', $policy);
    Gate::policy($pemilik, 'policy-uji-file');
}

function policyUjiFileMenjawab(mixed $jawaban): PolicyUjiFile
{
    return new PolicyUjiFile(fn () => $jawaban);
}

/** @return list<array<string, mixed>> */
function isiTabelFiles(): array
{
    return DB::table('files')->orderBy('id')->get()->map(fn (stdClass $baris): array => (array) $baris)->all();
}

beforeEach(function () {
    $this->pengunggah = User::factory()->create();
    $this->file = File::factory()->create([
        'owner_type' => PemilikUjiFile::class,
        'uploader_id' => $this->pengunggah->id,
        'wrapped_key' => KUNCI_TERBUNGKUS_UJI_FILE,
    ]);
});

it('punya kolom yang diminta saja, tanpa nama asli berkas', function () {
    $bolehKosong = array_column(Schema::getColumns('files'), 'nullable', 'name');

    // Kolom baru di sini perlu ditinjau dulu: nama asli berkas sengaja tidak disimpan, karena sering memuat NIK.
    expect($bolehKosong)->toEqual([
        'id' => false, 'uuid' => false, 'owner_type' => false, 'type' => false, 'size' => false, 'wrapped_key' => true, 'uploader_id' => false,
        'expires_at' => true, 'deleted_at' => true, 'created_at' => true, 'updated_at' => true,
    ])->and(Schema::getForeignKeys('files'))->toBe([]);
});

it('menyimpan dan membaca kembali baris berkas lewat uuid', function () {
    $file = File::factory()->create(['type' => FileType::Png, 'size' => 2048, 'expires_at' => '2027-01-15 08:30:00', 'wrapped_key' => null]);
    $dibaca = File::query()->where('uuid', $file->uuid)->sole();

    expect($file->uuid)->toBeUuid()
        ->and($dibaca->uuid)->toBe($file->uuid)
        ->and($dibaca->getKey())->toBeInt()->toBe($file->id)
        ->and($dibaca->type)->toBe(FileType::Png)
        ->and($dibaca->size)->toBe(2048)
        ->and($dibaca->wrapped_key)->toBeNull()
        ->and($dibaca->expires_at->toIso8601String())->toBe('2027-01-15T08:30:00+00:00');
});

it('memakai uuid di alamat, dan tidak menerima id', function () {
    Route::get('/uji-file/{file}', ['as' => 'uji-file', 'uses' => fn (File $file): string => $file->uuid])->middleware(SubstituteBindings::class);

    expect(route('uji-file', $this->file))->toBe(url('/uji-file/'.$this->file->uuid));

    $this->get('/uji-file/'.$this->file->uuid)->assertOk()->assertContent($this->file->uuid);
    // Nilai yang bukan uuid berakhir 404, bukan galat dari PostgreSQL.
    $this->get('/uji-file/'.$this->file->id)->assertNotFound();
});

it('bisa dicatat AccessLogger dengan id berkasnya', function () {
    app(AccessLogger::class)->record($this->pengunggah, AccessAction::Download, $this->file);

    expect((array) DB::table('access_logs')->sole(['user_id', 'subject_type', 'subject_id']))
        ->toBe(['user_id' => $this->pengunggah->id, 'subject_type' => File::class, 'subject_id' => isiTabelFiles()[0]['id']]);
});

it('menolak uuid yang sudah dipakai', function () {
    expect(fn () => DB::transaction(fn () => File::factory()->create(['uuid' => $this->file->uuid])))
        ->toThrow(fn (QueryException $galat) => expect($galat->getCode())->toBe('23505'))
        ->and(isiTabelFiles())->toHaveCount(1);
});

it('menandai baris sebagai terhapus tanpa membuangnya', function () {
    $this->file->delete();

    expect(File::query()->count())->toBe(0)
        ->and(isiTabelFiles())->toHaveCount(1)
        ->and(isiTabelFiles()[0]['deleted_at'])->not->toBeNull();
});

it('menolak nilai yang tidak mungkin benar di database', function (array $nilai) {
    expect(fn () => DB::transaction(fn () => File::factory()->create($nilai)))
        ->toThrow(fn (QueryException $galat) => expect($galat->getCode())->toBe('23514'))
        ->and(isiTabelFiles())->toHaveCount(1);
})->with([
    'NIK sebagai id pengunggah' => [['uploader_id' => 9971040404040004]],
    'berkas kosong' => [['size' => 0]],
]);

it('tidak memuat kunci terbungkus di toArray() dan toJson()', function () {
    $dibaca = File::query()->sole();

    expect($dibaca->wrapped_key)->toBe(KUNCI_TERBUNGKUS_UJI_FILE);

    foreach ([$this->file, $dibaca] as $file) {
        expect($file->toArray())->toHaveKey('uuid')->not->toHaveKey('wrapped_key')
            ->and($file->toJson())->toContain($file->uuid)->not->toContain('wrapped_key')->not->toContain(KUNCI_TERBUNGKUS_UJI_FILE);
    }
});

it('membiarkan pengunggah dihapus tanpa mengubah baris berkasnya', function () {
    $lama = isiTabelFiles();

    $this->pengunggah->delete();

    expect(User::query()->whereKey($this->pengunggah->id)->exists())->toBeFalse()
        ->and($lama)->toHaveCount(1)
        ->and($lama[0]['uploader_id'])->toBe($this->pengunggah->id)
        ->and(isiTabelFiles())->toBe($lama);
});

it('meneruskan pengguna dan berkasnya ke policy pemilik', function () {
    $lain = User::factory()->create();
    pasangPolicyUjiFile(new PolicyUjiFile(fn (User $user, File $file): bool => $user->is($this->pengunggah) && $file->is($this->file)));

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeTrue()
        ->and(Gate::forUser($lain)->allows('view', $this->file))->toBeFalse()
        ->and(Gate::forUser($this->pengunggah)->allows('view', File::factory()->create(['owner_type' => PemilikUjiFile::class])))->toBeFalse()
        ->and(Gate::forUser(null)->allows('view', $this->file))->toBeFalse();
});

it('menerima izin berupa Response', function () {
    pasangPolicyUjiFile(policyUjiFileMenjawab(Response::allow()));

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeTrue();
});

it('menolak jawaban policy pemilik yang bukan izin', function (mixed $jawaban) {
    pasangPolicyUjiFile(policyUjiFileMenjawab($jawaban));

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeFalse();
})->with([
    'false' => [false],
    'null' => [null],
    'angka' => [1],
    'teks' => ['ditolak'],
    'array' => [['ditolak']],
    'objek' => [new stdClass],
    'Response' => [Response::deny()],
]);

it('mempertahankan alasan penolakan dari policy pemilik', function (Closure $jawaban) {
    pasangPolicyUjiFile(new PolicyUjiFile($jawaban));

    $hasil = Gate::forUser($this->pengunggah)->inspect('view', $this->file);

    expect($hasil->allowed())->toBeFalse()->and($hasil->status())->toBe(404);
})->with([
    'dikembalikan' => [fn () => Response::denyAsNotFound()],
    'dilempar' => [fn () => throw (new AuthorizationException)->asNotFound()],
]);

it('mematuhi before() di policy pemilik', function () {
    pasangPolicyUjiFile(new class(fn () => true) extends PolicyUjiFile
    {
        public function before(): false
        {
            return false;
        }
    });

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeFalse();
});

it('menolak pemilik tanpa policy atau tanpa method openFile', function (?object $policy) {
    if ($policy !== null) {
        pasangPolicyUjiFile($policy);
    }

    // Tanpa pemeriksaan sendiri, Gate akan beralih ke aksi umum bernama sama.
    Gate::define('openFile', fn (): bool => true);

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeFalse();
})->with([
    'tanpa policy' => [null],
    'tanpa method' => [new class
    {
        public function view(): true
        {
            return true;
        }
    }],
    'method tidak publik' => [new class
    {
        protected function openFile(): true
        {
            return true;
        }
    }],
]);

it('menolak jenis pemilik yang bukan model', function (?string $jenis) {
    // Policy yang selalu mengizinkan, supaya penolakannya pasti berasal dari jenis pemiliknya.
    pasangPolicyUjiFile(policyUjiFileMenjawab(true), (string) $jenis);
    $this->file->forceFill(['owner_type' => $jenis]);

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeFalse();
})->with(['', ' ', 'bukan class', '../../etc/passwd', 'App\Models\TidakAda', stdClass::class, Model::class, null]);

it('menolak berkas yang pemiliknya File sendiri', function () {
    $this->file->forceFill(['owner_type' => File::class]);

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeFalse();
});

it('menolak aksi lain, walau policy pemiliknya mengizinkan', function (string $aksi) {
    pasangPolicyUjiFile(policyUjiFileMenjawab(true));

    expect(Gate::forUser($this->pengunggah)->allows('view', $this->file))->toBeTrue()
        ->and(Gate::forUser($this->pengunggah)->allows($aksi, $this->file))->toBeFalse()
        ->and(Gate::forUser($this->pengunggah)->allows($aksi, File::class))->toBeFalse();
})->with(['viewAny', 'create', 'update', 'delete', 'restore', 'forceDelete', 'openFile', 'aksiLain']);

it('naik lagi setelah tabel files dihapus migrasi turun', function () {
    $migrasi = require database_path('migrations/2026_12_23_000003_create_files_table.php');
    $kolom = Schema::getColumns('files');

    $migrasi->down();
    expect(Schema::hasTable('files'))->toBeFalse();
    $migrasi->up();
    expect(Schema::getColumns('files'))->toBe($kolom);
});
