<?php

use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan. Nomor lainnya juga dikarang.
const NOMOR_UJI_KARYAWAN = ['nik' => '9971064506900021', 'bpjs_health_number' => '9999988880021', 'bpjs_employment_number' => 'UJIABC70021',
    'passport_number' => 'PASUJI0099121', 'residence_permit_number' => 'IZINUJI0099121', 'npwp_number' => '0999999999111021'];
const NOMOR_LAIN_UJI_KARYAWAN = ['nik' => '9971074507900022', 'bpjs_health_number' => '9999977770022', 'bpjs_employment_number' => 'UJIDEF60022',
    'passport_number' => 'PASUJI0088122', 'residence_permit_number' => 'IZINUJI0088122', 'npwp_number' => '999999999222022'];

// Nomor pertama, tetapi diketik dengan pemisah.
const KETIKAN_UJI_KARYAWAN = ['nik' => ' 99.7106 450690-0021', 'bpjs_health_number' => "99999-8888\u{A0}0021", 'bpjs_employment_number' => 'uji.abc 70021 ',
    'passport_number' => ' pas-uji 009.9121', 'residence_permit_number' => "izin/uji\u{A0}0099-121", 'npwp_number' => "09.999.999.99\u{A0}11-1021"];

const KOLOM_UJI_KARYAWAN = ['nik' => ['nik', 'NIK'], 'BPJS Kesehatan' => ['bpjs_health_number', 'Nomor BPJS Kesehatan'],
    'BPJS Ketenagakerjaan' => ['bpjs_employment_number', 'Nomor BPJS Ketenagakerjaan'], 'paspor' => ['passport_number', 'Nomor paspor'],
    'izin tinggal' => ['residence_permit_number', 'Nomor izin tinggal'], 'NPWP' => ['npwp_number', 'NPWP']];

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

it('menyimpan semua nomor tanpa bisa dibaca lewat SQL, dan tetap menemukannya', function () {
    [$kiriman] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: ['nationality' => 'ID', ...KETIKAN_UJI_KARYAWAN]));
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
    $karyawan = $simpan->handle('EMP 01', 'Uji Satu', null, numbers: ['nationality' => 'ID', ...NOMOR_UJI_KARYAWAN]);
    $isi = fn () => nomorKaryawan($karyawan->fresh());

    $simpan->handle('EMP 02', 'Uji Dua', null, $karyawan->fresh());
    expect($isi())->toBe(NOMOR_UJI_KARYAWAN);

    $simpan->handle('EMP 02', 'Uji Dua', null, $karyawan->fresh(), ['nik' => NOMOR_LAIN_UJI_KARYAWAN['nik'], 'bpjs_health_number' => $kosong]);
    expect($isi())->toBe([...NOMOR_UJI_KARYAWAN, 'nik' => NOMOR_LAIN_UJI_KARYAWAN['nik'], 'bpjs_health_number' => null])
        ->and(DB::table('employees')->whereNotNull('bpjs_health_number_index')->count())->toBe(0);
})->with(['null' => null, 'teks kosong' => '', 'hanya pemisah' => ' - ']);

it('mengizinkan banyak karyawan tanpa nomor', function (?string $kosong) {
    // Selain NIK, yang wajib untuk WNI. WNA tanpa NIK diuji di EmployeeNationalityTest.
    $tanpa = array_diff(array_keys(NOMOR_UJI_KARYAWAN), ['nik']);

    foreach (['EMP 01', 'EMP 02'] as $nomorInduk) {
        app(SaveEmployee::class)->handle($nomorInduk, 'Uji Satu', null, numbers: [...AlatUjiOrganisasi::wni(), ...array_fill_keys($tanpa, $kosong)]);
    }

    expect(Employee::query()->whereNull($tanpa)->count())->toBe(2);
})->with(['null' => null, 'teks kosong' => '']);

it('menolak nomor yang sudah dipakai walau ditulis dengan pemisah, tanpa mengirim atau menampilkannya', function (string $kolom, string $sebutan) {
    $simpan = app(SaveEmployee::class);
    $pemilik = $simpan->handle('EMP 01', 'Rahasia Satu', null, numbers: ['nationality' => 'ID', ...NOMOR_UJI_KARYAWAN]);
    $lain = $simpan->handle('EMP 02', 'Uji Dua', null, numbers: ['nationality' => 'ID', ...NOMOR_LAIN_UJI_KARYAWAN]);
    $semula = teksTabelKaryawan('employees');
    $ganda = [$kolom => KETIKAN_UJI_KARYAWAN[$kolom]];
    $lengkap = [...AlatUjiOrganisasi::wni(), ...$ganda];

    foreach ([new Employee, $lain->fresh()] as $karyawan) {
        [$kiriman, $galat] = kirimanKaryawan(fn () => $simpan->handle('EMP 03', 'Uji Tiga', null, $karyawan, $lengkap));

        expect($galat)->toBeInstanceOf(EmployeeRejected::class)
            ->and($galat->getMessage())->toBe("{$sebutan} ini sudah dipakai.")
            ->and((string) $galat)->not->toContain('Rahasia')
            ->and($kiriman)->toContain("{$kolom}_index")
            ->and(bocorNomorKaryawan($kiriman.$galat))->toBe([]);
    }

    expect(teksTabelKaryawan('employees'))->toBe($semula)
        // Menyimpan lagi nomor milik sendiri bukan nomor ganda.
        ->and($simpan->handle('EMP 01', 'Uji Satu', null, $pemilik, $ganda)->fresh()->{$kolom})->toBe(NOMOR_UJI_KARYAWAN[$kolom]);
    // Nomor izin tinggal boleh sama, karena keunikannya tidak diminta.
})->with(array_diff_key(KOLOM_UJI_KARYAWAN, ['izin tinggal' => true]));

it('menolak nomor yang salah format tanpa mengirim atau menampilkannya', function (string $kolom, string $sebutan) {
    // Satu angka lebih, dan untuk yang panjangnya longgar, cukup banyak untuk melewati batasnya.
    [$lebih, $aturan] = match ($kolom) {
        'passport_number', 'residence_permit_number' => [str_repeat('0', 20), 'harus 5 sampai '],
        'npwp_number' => ['0', 'harus 15 atau 16 angka.'],
        default => ['0', 'harus tepat '],
    };
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [$kolom => KETIKAN_UJI_KARYAWAN[$kolom].$lebih]));

    expect($galat)->toBeInstanceOf(EmployeeRejected::class)
        ->and($galat->getMessage())->toStartWith("{$sebutan} ditolak: {$aturan}")
        ->and((string) $galat)->toContain('SaveEmployee')
        ->and($galat->getPrevious())->toBeNull()
        ->and(bocorNomorKaryawan((string) $galat))->toBe([])
        ->and(argumenSaveEmployee($galat))->toContain('SensitiveParameterValue')
        ->and(bocorNomorKaryawan(argumenSaveEmployee($galat)))->toBe([])
        ->and($kiriman)->toBe('');
})->with(KOLOM_UJI_KARYAWAN);

it('tidak mengirim atau menampilkan nomor yang salah kolom atau yang datanya belum lengkap', function (array $isi, string $pesan) {
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: $isi));

    expect($galat)->toBeInstanceOf(EmployeeRejected::class)
        ->and($galat->getMessage())->toStartWith($pesan)
        ->and($galat->getPrevious())->toBeNull()
        ->and(argumenSaveEmployee($galat))->toContain('SensitiveParameterValue')
        ->and(bocorNomorKaryawan($kiriman.$galat.argumenSaveEmployee($galat)))->toBe([]);
})->with([
    'NIK di kewarganegaraan' => [['nationality' => NOMOR_UJI_KARYAWAN['nik']], 'Kewarganegaraan harus kode negara'],
    'paspor di tanggal' => [['residence_permit_expires_on' => NOMOR_UJI_KARYAWAN['passport_number']], 'Tanggal berakhir izin tinggal harus'],
    'WNA tanpa tanggal' => [['nationality' => 'JP', ...NOMOR_UJI_KARYAWAN], 'Nomor paspor, nomor izin tinggal, dan'],
    'tanpa kewarganegaraan' => [NOMOR_UJI_KARYAWAN, 'Kewarganegaraan wajib diisi.'],
]);

it('menolak nama kolom yang salah sebelum nomornya dikirim ke database', function (string $kolom) {
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [$kolom => NOMOR_UJI_KARYAWAN['nik']]));

    // Jejaknya tidak diperiksa di sini, karena memuat nama kolom dari isian tes ini sendiri.
    expect($galat)->toBeInstanceOf(LogicException::class)
        ->and(bocorNomorKaryawan($galat->getMessage()))->toBe([])
        ->and($kiriman)->toBe('');
})->with(['salah ketik' => 'bpjs', 'kolom biasa' => 'name', 'tertukar dengan nomornya' => NOMOR_UJI_KARYAWAN['nik']]);

it('menahan nilai polos, pasangan tidak lengkap, dan nomor ganda yang ditulis lewat SQL', function (string $kolom) {
    $pemilik = Employee::factory()->create(NOMOR_UJI_KARYAWAN);
    // Kewarganegaraannya yang membolehkan kolom ini kosong.
    $lain = Employee::factory()->create([...NOMOR_LAIN_UJI_KARYAWAN, 'nationality' => $kolom === 'nik' ? 'JP' : 'ID']);
    $ubah = fn (array $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->where('id', $lain->id)->update($isi));
    $index = DB::table('employees')->where('id', $pemilik->id)->value("{$kolom}_index");

    expect($ubah([$kolom => NOMOR_LAIN_UJI_KARYAWAN[$kolom]]))->toBe("employees_{$kolom}_cipher_check")
        ->and($ubah(["{$kolom}_index" => NOMOR_LAIN_UJI_KARYAWAN[$kolom]]))->toBe("employees_{$kolom}_index_check")
        ->and($ubah([$kolom => null]))->toBe("employees_{$kolom}_pair_check")
        ->and($ubah(["{$kolom}_index" => null]))->toBe("employees_{$kolom}_pair_check")
        ->and($ubah(["{$kolom}_index" => $index]))->toBe($kolom === 'residence_permit_number' ? null : "employees_{$kolom}_index_unique")
        ->and($ubah([$kolom => null, "{$kolom}_index" => null]))->toBeNull();
})->with(KOLOM_UJI_KARYAWAN);

it('tidak menampilkan nomor dan index-nya di toArray() dan toJson()', function () {
    $karyawan = Employee::factory()->foreigner()->create(NOMOR_UJI_KARYAWAN);

    foreach ([$karyawan, $karyawan->fresh()] as $satu) {
        expect(array_keys($satu->toArray()))->toEqualCanonicalizing(['id', 'employee_number', 'name', 'user_id', 'created_at', 'updated_at', 'nationality', 'residence_permit_expires_on'])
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

    // WNA, supaya NIK-nya bisa dikosongkan.
    $karyawan = $simpan->handle('EMP 01', 'Uji', null, numbers: ['nationality' => 'JP', 'residence_permit_expires_on' => '2027-01-31', ...NOMOR_UJI_KARYAWAN]);
    $catat();
    $simpan->handle('EMP 01', 'Uji', null, $karyawan, ['nationality' => 'KR', 'residence_permit_expires_on' => '2028-02-29', ...NOMOR_LAIN_UJI_KARYAWAN]);
    $catat();
    $simpan->handle('EMP 01', 'Uji', null, $karyawan, ['nik' => null]);
    $karyawan->delete();

    $samar = fn (string ...$kolom) => array_fill_keys([...$kolom, ...array_map(fn (string $satu) => "{$satu}_index", $kolom)], '[BERUBAH]');
    // Kewarganegaraan dan masa izin tinggal ikut disamarkan, karena isi `audits` tidak bisa dihapus.
    $semua = [...$samar(...array_keys(NOMOR_UJI_KARYAWAN)), 'nationality' => '[BERUBAH]', 'residence_permit_expires_on' => '[BERUBAH]'];
    $utuh = ['employee_number' => 'EMP 01', 'user_id' => null, 'name' => '[BERUBAH]', ...$semua];
    $teks = teksTabelKaryawan('audits');

    expect(AlatUjiOrganisasi::riwayat($karyawan))->toEqual([
        ['created', [], $utuh], ['updated', $semua, $semua], ['updated', $samar('nik'), $samar('nik')], ['deleted', $utuh, []],
    ])->and($sandi)->toHaveCount(24)
        ->and(array_filter($sandi, fn (string $satu) => str_contains($teks, $satu)))->toBe([])
        ->and(bocorNomorKaryawan($teks))->toBe([])
        ->and($teks)->not->toContain('JP')->not->toContain('KR')->not->toContain('2027-01-31')->not->toContain('2028-02-29');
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

    expect(Employee::factory()->create(['bpjs_health_number' => null])->fresh()->bpjs_health_number)->toBeNull()
        ->and($karyawan->unique('nationality')->pluck('nationality')->all())->toBe(['ID']);
});

it('membuat NPWP fiktif hanya bila diminta, dalam bentuk 15 maupun 16 digit', function (int $digit, string $pola) {
    $nomor = Employee::factory()->withNpwp($digit)->count(20)->create()->fresh()->pluck('npwp_number');

    expect($nomor->unique())->toHaveCount(20)->each->toMatch($pola)
        ->and(Employee::factory()->create()->npwp_number)->toBeNull()
        ->and(Employee::factory()->withNpwp($digit)->create(['npwp_number' => null])->npwp_number)->toBeNull()
        ->and(array_keys(Employee::factory()->withNpwp($digit)->raw()))->not->toContain('npwp_number');
})->with([[15, '/^9{9}\d{6}$/'], [16, '/^09{9}\d{6}$/']]);

it('menemukan dan menolak NPWP ganda lewat bentuk 15 maupun 16 digitnya, apa pun yang tersimpan', function (string $tersimpan, array $bentukLain) {
    $simpan = app(SaveEmployee::class);
    $pemilik = $simpan->handle('EMP 01', 'Rahasia Satu', null, numbers: [...AlatUjiOrganisasi::wni(), 'npwp_number' => $tersimpan]);
    Employee::factory()->withNpwp()->create();
    $semula = teksTabelKaryawan('employees');

    foreach ([$tersimpan, ...$bentukLain] as $bentuk) {
        $isi = [...AlatUjiOrganisasi::wni(), 'npwp_number' => $bentuk];
        [$kiriman, $galat] = kirimanKaryawan(fn () => $simpan->handle('EMP 02', 'Uji Dua', null, numbers: $isi));

        expect(Employee::whereEncrypted('npwp_number', $bentuk)->pluck('id')->all())->toBe([$pemilik->id])
            ->and($galat)->toBeInstanceOf(EmployeeRejected::class)
            ->and($galat->getMessage())->toBe('NPWP ini sudah dipakai.')
            ->and($kiriman)->toContain('insert into "employees"')
            // Tanpa nol di depan, supaya kedua bentuknya terperiksa.
            ->and(preg_replace('/[^0-9A-Za-z]/', '', $kiriman.$galat))->not->toContain('9999999993')->not->toContain('Rahasia');
    }

    expect($pemilik->fresh()->npwp_number)->toBe($tersimpan)->and(teksTabelKaryawan('employees'))->toBe($semula);
})->with([
    'tersimpan 15 digit' => ['999999999333021', ['0999999999333021', '0999 9999 9933 3021', '99.999.999.9-333.021']],
    'tersimpan 16 digit' => ['0999999999333021', ['999999999333021', '99.999.999.9-333.021', '0999-9999-9933-3021']],
]);

it('menolak nomor pengisi di NPWP dan NIK, juga untuk pemakai pertamanya', function (string $kolom, string $nomor) {
    [$kiriman, $galat] = kirimanKaryawan(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [...AlatUjiOrganisasi::wni(), $kolom => $nomor]));
    Employee::factory()->withNpwp()->create();

    expect($galat)->toBeInstanceOf(EmployeeRejected::class)
        ->and($galat->getMessage())->toBe(['nik' => 'NIK ditolak: ini bukan NIK karyawan, isi NIK yang sebenarnya.', 'npwp_number' => 'NPWP ditolak: ini bukan NPWP karyawan, kosongkan saja.'][$kolom])
        ->and($kiriman)->toBe('')
        ->and(Employee::whereEncrypted($kolom, $nomor)->count())->toBe(0);
})->with(['nik', 'npwp_number'])->with(['9990000000999000', '9990.0000-0099 9000', '0000000000000000', '0000 0000 0000 0000']);

it('menolak NPWP 15 angka nol', function (string $nomor) {
    expect(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: [...AlatUjiOrganisasi::wni(), 'npwp_number' => $nomor]))
        ->toThrow(EmployeeRejected::class, 'NPWP ditolak: ini bukan NPWP karyawan, kosongkan saja.')
        ->and(Employee::whereEncrypted('npwp_number', $nomor)->count())->toBe(0);
})->with(['000000000000000', '00.000.000.0-000.000']);

it('menolak NPWP yang sama dengan NIK sebelum mengirim apa pun, yang mana pun yang diubah', function (string $nik, string $npwp) {
    $simpan = app(SaveEmployee::class);
    $wni = Employee::factory()->create(['nik' => $nik]);
    $wna = Employee::factory()->foreigner()->create(['npwp_number' => $npwp]);
    $semula = teksTabelKaryawan('employees');

    foreach ([[new Employee, ['nationality' => 'ID', 'nik' => $nik, 'npwp_number' => $npwp]], [$wni->fresh(), ['npwp_number' => $npwp]], [$wna->fresh(), ['nik' => $nik]]] as [$karyawan, $isi]) {
        [$kiriman, $galat] = kirimanKaryawan(fn () => $simpan->handle('EMP 01', 'Uji Satu', null, $karyawan, $isi));

        expect($galat)->toBeInstanceOf(EmployeeRejected::class)
            ->and($galat->getMessage())->toBe('NPWP ini sama dengan NIK. Kosongkan NPWP-nya, karena NIK sudah berlaku sebagai NPWP.')
            ->and($kiriman)->toBe('')
            ->and(preg_replace('/\D/', '', (string) $galat))->not->toContain('9971064506');
    }

    expect(teksTabelKaryawan('employees'))->toBe($semula);
    $wni->delete();

    // WNA yang mendapat NIK: NIK diisi dan NPWP dikosongkan dalam satu penyimpanan.
    $simpan->handle('EMP 01', 'Uji Satu', null, $wna->fresh(), ['nik' => $nik, 'npwp_number' => null]);
    expect([$wna->fresh()->nik, $wna->fresh()->npwp_number])->toBe([$nik, null]);
})->with(['sama persis' => ['9971064506900021', '9971064506900021'], 'dengan pemisah' => ['9971064506900021', '9971.0645.0690.0021']]);

it('tetap bisa mengubah karyawan yang NIK atau NPWP-nya rusak, dan tetap menolak NPWP yang sama dengan NIK', function (string $rusak, string $lain) {
    $simpan = app(SaveEmployee::class);
    // Keduanya berkode wilayah 99, karena bergantian dipakai sebagai NIK.
    $nomor = ['nik' => NOMOR_UJI_KARYAWAN['nik'], 'npwp_number' => '9971084508900023'];
    $karyawan = Employee::factory()->create($nomor);
    DB::table('employees')->update([$rusak => new Encrypter(random_bytes(32), 'aes-256-cbc')->encryptString($nomor[$rusak])]);
    $ubah = fn (array $isi) => $simpan->handle('EMP 01', 'Uji Dua', null, $karyawan->fresh(), $isi);

    expect($ubah([])->name)->toBe('Uji Dua')
        ->and(fn () => $ubah([$lain => $nomor[$rusak]]))->toThrow(EmployeeRejected::class, 'NPWP ini sama dengan NIK.')
        ->and(fn () => $ubah([$rusak => $nomor[$lain]]))->toThrow(EmployeeRejected::class, 'NPWP ini sama dengan NIK.')
        ->and($ubah([$lain => NOMOR_LAIN_UJI_KARYAWAN[$lain]])->fresh()->{$lain})->toBe(NOMOR_LAIN_UJI_KARYAWAN[$lain])
        ->and($ubah([$rusak => $nomor[$rusak]])->fresh()->{$rusak})->toBe($nomor[$rusak]);
})->with(['NIK rusak' => ['nik', 'npwp_number'], 'NPWP rusak' => ['npwp_number', 'nik']]);

it('menghapus kolom, index, dan CHECK saat migrasinya turun, lalu memasangnya lagi', function () {
    // Migrasi data WNA ikut turun, karena CHECK-nya menyebut kolom `nik`. Migrasi NPWP juga, supaya semua kolomnya teruji.
    $migrasi = ['--path' => ['database/migrations/2026_12_24_000400_add_identity_numbers_to_employees_table.php',
        'database/migrations/2026_12_24_000500_add_nationality_to_employees_table.php',
        'database/migrations/2026_12_31_000200_add_npwp_number_to_employees_table.php']];
    $susunan = fn () => [
        Schema::getColumnListing('employees'),
        DB::table('pg_constraint')->whereRaw("conrelid = 'employees'::regclass")->orderBy('conname')->pluck('conname')->all(),
        DB::table('pg_indexes')->where('tablename', 'employees')->orderBy('indexname')->pluck('indexname')->all(),
    ];
    Employee::factory()->create();
    $naik = $susunan();

    $this->artisan('migrate:rollback', $migrasi)->assertSuccessful();
    expect($susunan()[0])->toBe(['id', 'employee_number', 'name', 'user_id', 'created_at', 'updated_at'])
        ->and(preg_grep('/nik|bpjs|npwp/', array_merge(...$susunan())))->toBe([])
        ->and(DB::table('employees')->count())->toBe(1);

    $this->artisan('migrate', $migrasi)->assertSuccessful();
    expect($susunan())->toBe($naik);
});
