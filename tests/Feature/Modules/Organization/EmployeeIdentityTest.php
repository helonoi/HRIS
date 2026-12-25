<?php

use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan. Nomor BPJS-nya juga dikarang.
const NOMOR_UJI_KARYAWAN = ['nik' => '9971064506900021', 'bpjs_health_number' => '9999988880021', 'bpjs_employment_number' => 'UJIABC70021'];
const NOMOR_LAIN_UJI_KARYAWAN = ['nik' => '9971074507900022', 'bpjs_health_number' => '9999977770022', 'bpjs_employment_number' => 'UJIDEF60022'];

// Nomor pertama, tetapi diketik dengan pemisah.
const KETIKAN_UJI_KARYAWAN = ['nik' => ' 99.7106 450690-0021', 'bpjs_health_number' => "99999-8888\u{A0}0021", 'bpjs_employment_number' => 'uji.abc 70021 '];

const KOLOM_UJI_KARYAWAN = ['nik' => ['nik', 'NIK'], 'BPJS Kesehatan' => ['bpjs_health_number', 'Nomor BPJS Kesehatan'],
    'BPJS Ketenagakerjaan' => ['bpjs_employment_number', 'Nomor BPJS Ketenagakerjaan']];

/** Membawa seluruh isi modelnya ke antrean. */
class PekerjaanUjiKaryawan implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(public Employee $karyawan, public string $cara) {}

    public function handle(SaveEmployee $simpan): void
    {
        match ($this->cara) {
            'ganda lewat Action' => $simpan->handle('EMP 09', 'Uji', null, $this->karyawan, KETIKAN_UJI_KARYAWAN),
            'salah format lewat Action' => $simpan->handle('EMP 09', 'Uji', null, $this->karyawan, ['nik' => NOMOR_UJI_KARYAWAN['nik'].'0']),
            'ganda lewat model' => $this->karyawan->forceFill(KETIKAN_UJI_KARYAWAN)->save(),
        };
    }
}

/** Membawa id modelnya saja, seperti job pada umumnya. */
class PekerjaanUjiKaryawanBerId extends PekerjaanUjiKaryawan
{
    use SerializesModels;
}

/**
 * Nomor uji yang terbaca di teks ini, juga bila ditulis dengan pemisah. Cukup sepuluh karakter pertama, karena
 * PHP memotong argumen di jejak galat.
 *
 * @return list<string>
 */
function bocorNomorKaryawan(string $teks): array
{
    $polos = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $teks));

    return array_values(array_filter([...array_values(NOMOR_UJI_KARYAWAN), ...array_values(NOMOR_LAIN_UJI_KARYAWAN)],
        fn (string $nomor) => str_contains($polos, substr($nomor, 0, 10))));
}

/** Semua yang dikirim ke database selama $aksi, juga yang gagal, beserta galatnya bila ada. */
function kirimanKaryawan(Closure $aksi): array
{
    $kiriman = '';
    DB::connection()->beforeExecuting(function (string $sql, array $isian) use (&$kiriman) {
        $kiriman .= $sql.' '.json_encode($isian, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    });
    // Tanpa ini, PHP bisa membuang isi argumen dari jejaknya, dan tesnya lulus tanpa memeriksa apa pun.
    $semula = ini_set('zend.exception_ignore_args', '0');

    try {
        $aksi();
    } catch (Throwable $galat) {
    } finally {
        ini_set('zend.exception_ignore_args', (string) $semula);
    }

    return [$kiriman, $galat ?? null];
}

/** Isi argumen SaveEmployee di jejak galat, tanpa modelnya. Teks galat hanya menulis array sebagai `Array`. */
function argumenSaveEmployee(Throwable $galat): string
{
    $jejak = array_filter($galat->getTrace(), fn (array $baris) => ($baris['class'] ?? '') === SaveEmployee::class);

    return print_r(array_filter(array_merge(...array_column($jejak, 'args')), fn (mixed $satu) => ! $satu instanceof Employee), true);
}

/** @return array<string, ?string> */
function nomorKaryawan(Employee $karyawan): array
{
    return array_map(fn (string $kolom) => $karyawan->{$kolom}, array_combine(array_keys(NOMOR_UJI_KARYAWAN), array_keys(NOMOR_UJI_KARYAWAN)));
}

function teksTabelKaryawan(string $tabel): string
{
    return (string) DB::scalar("select string_agg(t::text, ' ' order by id) from {$tabel} t");
}

it('menyimpan ketiga nomor tanpa bisa dibaca lewat SQL, dan tetap menemukannya', function () {
    [$kiriman] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: KETIKAN_UJI_KARYAWAN));
    Employee::factory()->create(NOMOR_LAIN_UJI_KARYAWAN);
    $karyawan = Employee::query()->oldest('id')->first();

    expect(nomorKaryawan($karyawan))->toBe(NOMOR_UJI_KARYAWAN)
        ->and($kiriman)->toContain('insert into "employees"')
        ->and(bocorNomorKaryawan($kiriman))->toBe([])
        ->and(teksTabelKaryawan('employees'))->toContain('EMP 01', 'eyJpdiI6')
        ->and(bocorNomorKaryawan(teksTabelKaryawan('employees')))->toBe([])
        // Pemeriksanya sendiri memang mengenali nomor yang ditulis dengan pemisah.
        ->and(bocorNomorKaryawan(implode(' ', KETIKAN_UJI_KARYAWAN)))->toBe(array_values(NOMOR_UJI_KARYAWAN));

    foreach (KETIKAN_UJI_KARYAWAN as $kolom => $ketikan) {
        expect(Employee::whereEncrypted($kolom, $ketikan)->pluck('id')->all())->toBe([$karyawan->id]);
    }
});

it('tidak mengubah nomor yang tidak disebut, dan mengosongkan yang ditulis kosong', function (?string $kosong) {
    $simpan = app(SaveEmployee::class);
    $karyawan = $simpan->handle('EMP 01', 'Uji Satu', null, numbers: NOMOR_UJI_KARYAWAN);
    $isi = fn () => nomorKaryawan($karyawan->fresh());

    $simpan->handle('EMP 02', 'Uji Dua', null, $karyawan->fresh());
    expect($isi())->toBe(NOMOR_UJI_KARYAWAN);

    $simpan->handle('EMP 02', 'Uji Dua', null, $karyawan->fresh(), ['nik' => NOMOR_LAIN_UJI_KARYAWAN['nik'], 'bpjs_health_number' => $kosong]);
    expect($isi())->toBe([...NOMOR_UJI_KARYAWAN, 'nik' => NOMOR_LAIN_UJI_KARYAWAN['nik'], 'bpjs_health_number' => null])
        ->and(DB::table('employees')->whereNotNull('bpjs_health_number_index')->count())->toBe(0);
})->with(['null' => null, 'teks kosong' => '', 'hanya pemisah' => ' - ']);

it('mengizinkan banyak karyawan tanpa nomor', function (?string $kosong) {
    foreach (['EMP 01', 'EMP 02'] as $nomorInduk) {
        app(SaveEmployee::class)->handle($nomorInduk, 'Uji Satu', null, numbers: array_fill_keys(array_keys(NOMOR_UJI_KARYAWAN), $kosong));
    }

    expect(Employee::query()->whereNull(array_keys(NOMOR_UJI_KARYAWAN))->count())->toBe(2);
})->with(['null' => null, 'teks kosong' => '']);

it('menolak nomor yang sudah dipakai walau ditulis dengan pemisah, tanpa mengirim atau menampilkannya', function (string $kolom, string $sebutan) {
    $simpan = app(SaveEmployee::class);
    $pemilik = $simpan->handle('EMP 01', 'Rahasia Satu', null, numbers: NOMOR_UJI_KARYAWAN);
    $lain = $simpan->handle('EMP 02', 'Uji Dua', null, numbers: NOMOR_LAIN_UJI_KARYAWAN);
    $semula = teksTabelKaryawan('employees');
    $ganda = [$kolom => KETIKAN_UJI_KARYAWAN[$kolom]];

    foreach ([new Employee, $lain->fresh()] as $karyawan) {
        [$kiriman, $galat] = kirimanKaryawan(fn () => $simpan->handle('EMP 03', 'Uji Tiga', null, $karyawan, $ganda));

        expect($galat)->toBeInstanceOf(EmployeeRejected::class)
            ->and($galat->getMessage())->toBe("{$sebutan} ini sudah dipakai.")
            ->and((string) $galat)->not->toContain('Rahasia')
            ->and($kiriman)->toContain("{$kolom}_index")
            ->and(bocorNomorKaryawan($kiriman.$galat))->toBe([]);
    }

    expect(teksTabelKaryawan('employees'))->toBe($semula)
        // Menyimpan lagi nomor milik sendiri bukan nomor ganda.
        ->and($simpan->handle('EMP 01', 'Uji Satu', null, $pemilik, $ganda)->fresh()->{$kolom})->toBe(NOMOR_UJI_KARYAWAN[$kolom]);
})->with(KOLOM_UJI_KARYAWAN);

it('menolak nomor yang salah format tanpa mengirim atau menampilkannya', function (string $kolom, string $sebutan) {
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [$kolom => KETIKAN_UJI_KARYAWAN[$kolom].'0']));

    expect($galat)->toBeInstanceOf(EmployeeRejected::class)
        ->and($galat->getMessage())->toStartWith("{$sebutan} ditolak: harus tepat ")
        ->and((string) $galat)->toContain('SaveEmployee')
        ->and($galat->getPrevious())->toBeNull()
        ->and(bocorNomorKaryawan((string) $galat))->toBe([])
        ->and(argumenSaveEmployee($galat))->toContain('SensitiveParameterValue')
        ->and(bocorNomorKaryawan(argumenSaveEmployee($galat)))->toBe([])
        ->and($kiriman)->toBe('');
})->with(KOLOM_UJI_KARYAWAN);

it('menolak nama kolom yang salah sebelum nomornya dikirim ke database', function (string $kolom) {
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [$kolom => NOMOR_UJI_KARYAWAN['nik']]));

    // Jejaknya tidak diperiksa di sini, karena memuat nama kolom dari isian tes ini sendiri.
    expect($galat)->toBeInstanceOf(LogicException::class)
        ->and(bocorNomorKaryawan($galat->getMessage()))->toBe([])
        ->and($kiriman)->toBe('');
})->with(['salah ketik' => 'bpjs', 'kolom biasa' => 'name', 'tertukar dengan nomornya' => NOMOR_UJI_KARYAWAN['nik']]);

it('menahan nilai polos, pasangan tidak lengkap, dan nomor ganda yang ditulis lewat SQL', function (string $kolom) {
    [$pemilik, $lain] = [Employee::factory()->create(NOMOR_UJI_KARYAWAN), Employee::factory()->create()];
    $ubah = fn (array $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->where('id', $lain->id)->update($isi));
    $index = DB::table('employees')->where('id', $pemilik->id)->value("{$kolom}_index");

    expect($ubah([$kolom => NOMOR_LAIN_UJI_KARYAWAN[$kolom]]))->toBe("employees_{$kolom}_cipher_check")
        ->and($ubah(["{$kolom}_index" => NOMOR_LAIN_UJI_KARYAWAN[$kolom]]))->toBe("employees_{$kolom}_index_check")
        ->and($ubah([$kolom => null]))->toBe("employees_{$kolom}_pair_check")
        ->and($ubah(["{$kolom}_index" => null]))->toBe("employees_{$kolom}_pair_check")
        ->and($ubah(["{$kolom}_index" => $index]))->toBe("employees_{$kolom}_index_unique")
        ->and($ubah([$kolom => null, "{$kolom}_index" => null]))->toBeNull();
})->with(KOLOM_UJI_KARYAWAN);

it('tidak menampilkan nomor dan index-nya di toArray() dan toJson()', function () {
    $karyawan = Employee::factory()->create(NOMOR_UJI_KARYAWAN);

    foreach ([$karyawan, $karyawan->fresh()] as $satu) {
        expect(array_keys($satu->toArray()))->toEqualCanonicalizing(['id', 'employee_number', 'name', 'user_id', 'created_at', 'updated_at'])
            ->and(bocorNomorKaryawan($satu->toJson()))->toBe([]);
    }
});

it('hanya mencatat bahwa nomornya berubah di riwayat, untuk kejadian mana pun', function () {
    $simpan = app(SaveEmployee::class);
    $sandi = [];
    $catat = function () use (&$sandi) {
        $baris = (array) DB::table('employees')->sole();
        array_push($sandi, ...array_values(array_filter(array_intersect_key($baris, new Employee()->getCasts()), is_string(...))));
    };

    $karyawan = $simpan->handle('EMP 01', 'Uji', null, numbers: NOMOR_UJI_KARYAWAN);
    $catat();
    $simpan->handle('EMP 01', 'Uji', null, $karyawan, NOMOR_LAIN_UJI_KARYAWAN);
    $catat();
    $simpan->handle('EMP 01', 'Uji', null, $karyawan, ['nik' => null]);
    $karyawan->delete();

    $samar = fn (string ...$kolom) => array_fill_keys([...$kolom, ...array_map(fn (string $satu) => "{$satu}_index", $kolom)], '[BERUBAH]');
    $semua = $samar(...array_keys(NOMOR_UJI_KARYAWAN));
    $utuh = ['employee_number' => 'EMP 01', 'user_id' => null, 'name' => '[BERUBAH]', ...$semua];
    $teks = teksTabelKaryawan('audits');

    expect(AlatUjiOrganisasi::riwayat($karyawan))->toEqual([
        ['created', [], $utuh], ['updated', $semua, $semua], ['updated', $samar('nik'), $samar('nik')], ['deleted', $utuh, []],
    ])->and($sandi)->toHaveCount(12)
        ->and(array_filter($sandi, fn (string $satu) => str_contains($teks, $satu)))->toBe([])
        ->and(bocorNomorKaryawan($teks))->toBe([]);
});

it('tidak meninggalkan nomor di failed_jobs dan log saat job yang membawa karyawan gagal', function (string $job, string $cara, string $pesan) {
    Employee::factory()->create(NOMOR_UJI_KARYAWAN);
    $karyawan = Employee::factory()->create(NOMOR_LAIN_UJI_KARYAWAN);
    $log = tempnam(sys_get_temp_dir(), 'karyawan');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);

    dispatch(new $job($karyawan, $cara))->onConnection('database');
    [$kiriman] = kirimanKaryawan(fn () => Artisan::call('queue:work', ['connection' => 'database', '--once' => true]));
    $isiLog = file_get_contents($log);
    unlink($log);
    $gagal = DB::table('failed_jobs')->sole();

    expect($gagal->payload)->toContain($job)
        ->and($gagal->exception)->toContain($pesan)
        ->and($isiLog)->toContain($pesan)
        ->and(bocorNomorKaryawan(teksTabelKaryawan('failed_jobs').$isiLog.$kiriman))->toBe([]);
})->with(['seluruh isi model' => PekerjaanUjiKaryawan::class, 'id saja' => PekerjaanUjiKaryawanBerId::class])->with([
    ['ganda lewat Action', 'ini sudah dipakai.'],
    ['salah format lewat Action', 'NIK ditolak: harus tepat 16 angka.'],
    ['ganda lewat model', '_index_unique'],
]);

it('membuat karyawan fiktif dengan NIK berawalan 99 dan nomor yang tidak berulang', function () {
    $karyawan = Employee::factory()->count(50)->create();

    foreach (['nik' => ['/^99\d{14}$/', SensitiveValue::Nik], 'bpjs_health_number' => ['/^99999\d{8}$/', SensitiveValue::BpjsHealth],
        'bpjs_employment_number' => ['/^FIKTIF\d{5}$/', SensitiveValue::BpjsEmployment]] as $kolom => [$pola, $jenis]) {
        expect($karyawan->pluck($kolom)->unique())->toHaveCount(50)->each->toMatch($pola)
            ->and($karyawan->every(fn (Employee $satu) => $jenis->normalize($satu->{$kolom}) === $satu->{$kolom}))->toBeTrue();
    }

    expect(Employee::factory()->create(['nik' => null])->fresh()->nik)->toBeNull();
});

it('menghapus kolom, index, dan CHECK saat migrasinya turun, lalu memasangnya lagi', function () {
    $migrasi = ['--path' => 'database/migrations/2026_12_24_000400_add_identity_numbers_to_employees_table.php'];
    $susunan = fn () => [
        Schema::getColumnListing('employees'),
        DB::table('pg_constraint')->whereRaw("conrelid = 'employees'::regclass")->orderBy('conname')->pluck('conname')->all(),
        DB::table('pg_indexes')->where('tablename', 'employees')->orderBy('indexname')->pluck('indexname')->all(),
    ];
    Employee::factory()->create();
    $naik = $susunan();

    $this->artisan('migrate:rollback', $migrasi)->assertSuccessful();
    expect($susunan()[0])->toBe(['id', 'employee_number', 'name', 'user_id', 'created_at', 'updated_at'])
        ->and(preg_grep('/nik|bpjs/', array_merge(...$susunan())))->toBe([])
        ->and(DB::table('employees')->count())->toBe(1);

    $this->artisan('migrate', $migrasi)->assertSuccessful();
    expect($susunan())->toBe($naik);
});
