<?php

use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

// Semua nomor dikarang. Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const WNA_UJI_KEWARGANEGARAAN = ['nationality' => 'JP', 'passport_number' => 'FIKTIFP0001', 'residence_permit_number' => 'FIKTIFIZIN0001', 'residence_permit_expires_on' => '2027-01-31'];
const NIK_UJI_KEWARGANEGARAAN = '9971094509900041';

const PESAN_UJI_KEWARGANEGARAAN = [
    'employees_nationality_required_check' => 'Kewarganegaraan wajib diisi.',
    'employees_citizen_nik_check' => 'NIK wajib diisi untuk WNI.',
    'employees_foreigner_documents_check' => 'Nomor paspor, nomor izin tinggal, dan tanggal berakhirnya wajib diisi untuk WNA.',
];

/** CHECK kelengkapan yang seharusnya menolak data ini, atau null bila sudah lengkap. */
function kekuranganKewarganegaraan(array $isi): ?string
{
    return match ($isi['nationality']) {
        null => 'employees_nationality_required_check',
        'ID' => $isi['nik'] === null ? 'employees_citizen_nik_check' : null,
        default => in_array(null, array_intersect_key($isi, WNA_UJI_KEWARGANEGARAAN), true) ? 'employees_foreigner_documents_check' : null,
    };
}

/** @return list<array<string, ?string>> Semua kombinasi terisi dan kosong, untuk tanpa kewarganegaraan, WNI, dan WNA. */
function kombinasiKewarganegaraan(): array
{
    $terisi = ['nik' => NIK_UJI_KEWARGANEGARAAN, ...array_diff_key(WNA_UJI_KEWARGANEGARAAN, ['nationality' => true])];

    foreach ([null, 'ID', 'JP'] as $negara) {
        foreach (range(0, 15) as $bit) {
            $semua[] = ['nationality' => $negara, ...array_combine(array_keys($terisi),
                array_map(fn (string $nilai, int $urutan) => $bit >> $urutan & 1 ? $nilai : null, $terisi, range(0, 3)))];
        }
    }

    return $semua;
}

/** Pesan penolakan SaveEmployee, atau null bila diterima. Exception lain tidak ditangkap. */
function pesanKewarganegaraan(array $numbers, ?Employee $karyawan = null): ?string
{
    try {
        app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, $karyawan ?? new Employee, $numbers);
    } catch (EmployeeRejected $galat) {
        return $galat->getMessage();
    }

    return null;
}

/** @return array<string, ?string> NIK dan data WNA yang tersimpan. */
function isiKewarganegaraan(Employee $karyawan): array
{
    $tersimpan = $karyawan->fresh();
    $kolom = ['nik', ...array_keys(WNA_UJI_KEWARGANEGARAAN)];

    return array_combine($kolom, array_map(fn (string $satu) => $tersimpan->{$satu}, $kolom));
}

it('menolak setiap kombinasi yang tidak lengkap, lewat SaveEmployee maupun SQL langsung', function () {
    foreach (kombinasiKewarganegaraan() as $isi) {
        $constraint = kekuranganKewarganegaraan($isi);
        $jumlah[$constraint ?? 'lengkap'] = ($jumlah[$constraint ?? 'lengkap'] ?? 0) + 1;
        $baris = (new Employee)->forceFill(['employee_number' => 'EMP 01', 'name' => 'Uji Satu', ...$isi])->getAttributes();
        $keterangan = (string) json_encode($isi);

        expect(AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->insert($baris)))->toBe($constraint, $keterangan);
        DB::table('employees')->delete();

        expect(pesanKewarganegaraan($isi))->toBe(PESAN_UJI_KEWARGANEGARAAN[$constraint] ?? null, $keterangan)
            ->and(DB::table('employees')->count())->toBe($constraint === null ? 1 : 0);
        DB::table('employees')->delete();
    }

    expect($jumlah)->toEqual(['employees_nationality_required_check' => 16, 'employees_citizen_nik_check' => 8, 'employees_foreigner_documents_check' => 14, 'lengkap' => 10]);
});

it('memeriksa ulang kelengkapan saat baris yang sudah lengkap diubah lewat SQL', function () {
    $wni = Employee::factory()->create();
    $wna = Employee::factory()->foreigner()->create();
    $ubah = fn (Employee $karyawan, array $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->where('id', $karyawan->id)->update($isi));

    expect($ubah($wni, ['nationality' => 'JP']))->toBe('employees_foreigner_documents_check')
        ->and($ubah($wni, ['nationality' => null]))->toBe('employees_nationality_required_check')
        ->and($ubah($wni, ['nik' => null, 'nik_index' => null]))->toBe('employees_citizen_nik_check')
        ->and($ubah($wna, ['nationality' => 'ID']))->toBe('employees_citizen_nik_check')
        ->and($ubah($wna, ['passport_number' => null, 'passport_number_index' => null]))->toBe('employees_foreigner_documents_check')
        ->and($ubah($wna, ['residence_permit_number' => null, 'residence_permit_number_index' => null]))->toBe('employees_foreigner_documents_check')
        ->and($ubah($wna, ['residence_permit_expires_on' => null]))->toBe('employees_foreigner_documents_check')
        ->and($ubah($wna, ['nationality' => 'KR', 'residence_permit_expires_on' => '2020-02-29']))->toBeNull();
});

it('menerima WNA tanpa NIK, lalu menambahkan NIK-nya', function () {
    $simpan = app(SaveEmployee::class);
    $karyawan = $simpan->handle('EMP 01', 'Uji Satu', null, numbers: WNA_UJI_KEWARGANEGARAAN);
    $simpan->handle('EMP 02', 'Uji Dua', null, numbers: [...WNA_UJI_KEWARGANEGARAAN, 'passport_number' => 'FIKTIFP0002']);
    expect(Employee::query()->whereNull('nik')->count())->toBe(2);

    $simpan->handle('EMP 01', 'Uji Satu', null, $karyawan->fresh(), ['nik' => NIK_UJI_KEWARGANEGARAAN]);

    expect(Employee::whereEncrypted('nik', NIK_UJI_KEWARGANEGARAAN)->sole()->id)->toBe($karyawan->id)
        ->and(isiKewarganegaraan($karyawan))->toBe(['nik' => NIK_UJI_KEWARGANEGARAAN, ...WNA_UJI_KEWARGANEGARAAN]);
});

it('memeriksa ulang kelengkapan saat kewarganegaraan berubah, tanpa menghapus nomor lama', function () {
    $wna = app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: WNA_UJI_KEWARGANEGARAAN);
    $isi = fn () => isiKewarganegaraan($wna);
    $sebagaiWni = ['nik' => NIK_UJI_KEWARGANEGARAAN, ...WNA_UJI_KEWARGANEGARAAN, 'nationality' => 'ID'];

    expect(pesanKewarganegaraan(['nationality' => 'ID'], $wna->fresh()))->toBe('NIK wajib diisi untuk WNI.')
        ->and($isi())->toBe(['nik' => null, ...WNA_UJI_KEWARGANEGARAAN])
        ->and(pesanKewarganegaraan(['nationality' => 'ID', 'nik' => NIK_UJI_KEWARGANEGARAAN], $wna->fresh()))->toBeNull()
        ->and($isi())->toBe($sebagaiWni)
        // Kembali menjadi WNA cukup dengan data yang masih tersimpan, dan NIK-nya juga tetap ada.
        ->and(pesanKewarganegaraan(['nationality' => 'JP'], $wna->fresh()))->toBeNull()
        ->and($isi())->toBe([...$sebagaiWni, 'nationality' => 'JP']);

    // Dihapus hanya bila diminta. Setelah itu, dokumennya wajib diisi lagi untuk menjadi WNA.
    $kosong = ['passport_number' => null, 'residence_permit_number' => '', 'residence_permit_expires_on' => ' '];
    expect(pesanKewarganegaraan(['nationality' => 'ID', ...$kosong], $wna->fresh()))->toBeNull()
        ->and($isi())->toBe([...array_fill_keys(array_keys($sebagaiWni), null), 'nik' => NIK_UJI_KEWARGANEGARAAN, 'nationality' => 'ID'])
        ->and(pesanKewarganegaraan(['nationality' => 'JP'], $wna->fresh()))->toBe(PESAN_UJI_KEWARGANEGARAAN['employees_foreigner_documents_check'])
        ->and(pesanKewarganegaraan(['nationality' => ''], $wna->fresh()))->toBe('Kewarganegaraan wajib diisi.')
        ->and($isi()['nationality'])->toBe('ID');
});

it('mengganti nomor paspor yang diperpanjang, dan menyimpan izin yang sudah lewat apa adanya', function () {
    $karyawan = app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, numbers: WNA_UJI_KEWARGANEGARAAN);

    expect(pesanKewarganegaraan(['passport_number' => 'FIKTIFP0002', 'residence_permit_expires_on' => '2020-02-29'], $karyawan))->toBeNull()
        ->and($karyawan->fresh()->passport_number)->toBe('FIKTIFP0002')
        // Tanpa jam dan tanpa bergeser hari.
        ->and($karyawan->fresh()->toArray()['residence_permit_expires_on'])->toBe('2020-02-29')
        ->and(Schema::getColumnType('employees', 'residence_permit_expires_on'))->toBe('date')
        ->and(Employee::whereEncrypted('passport_number', WNA_UJI_KEWARGANEGARAAN['passport_number'])->count())->toBe(0);
});

it('menolak kewarganegaraan dan tanggal yang salah format sebelum dikirim', function (string $kolom, mixed $isi) {
    $jumlahKueri = 0;
    DB::connection()->beforeExecuting(function () use (&$jumlahKueri) {
        $jumlahKueri++;
    });
    $pesan = ['nationality' => 'Kewarganegaraan harus kode negara dua huruf besar, misalnya ID.',
        'residence_permit_expires_on' => 'Tanggal berakhir izin tinggal harus ditulis seperti 2027-01-31.'][$kolom];

    expect(pesanKewarganegaraan([...WNA_UJI_KEWARGANEGARAAN, $kolom => $isi]))->toBe($pesan)
        ->and($jumlahKueri)->toBe(0);
})->with([
    'huruf kecil' => ['nationality', 'jp'],
    'tiga huruf' => ['nationality', 'JPN'],
    'satu huruf' => ['nationality', 'J'],
    'bukan ASCII' => ['nationality', 'ÉÉ'],
    'NIK salah kolom' => ['nationality', NIK_UJI_KEWARGANEGARAAN],
    'NIK berupa bilangan' => ['nationality', (int) NIK_UJI_KEWARGANEGARAAN],
    'urutan Indonesia' => ['residence_permit_expires_on', '31-01-2027'],
    'dengan jam' => ['residence_permit_expires_on', '2027-01-31 00:00:00'],
    'tanggal yang tidak ada' => ['residence_permit_expires_on', '2027-02-29'],
    'tahun nol' => ['residence_permit_expires_on', '0000-01-01'],
    'paspor salah kolom' => ['residence_permit_expires_on', 'FIKTIFP0001'],
]);

it('menolak kode negara yang bukan dua huruf besar lewat SQL', function (string $kode) {
    $karyawan = Employee::factory()->foreigner()->create();

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->where('id', $karyawan->id)->update(['nationality' => $kode])))
        ->toBe('employees_nationality_check');
})->with(['', 'jp', 'J', 'JPN', 'J1', "JP\n", 'ÉÉ', NIK_UJI_KEWARGANEGARAAN]);

it('tidak menyebut pelanggaran CHECK lain sebagai data yang belum lengkap', function () {
    DB::statement("ALTER TABLE employees ADD CONSTRAINT uji_kewarganegaraan_check CHECK (name <> 'Uji Satu')");

    expect(fn () => pesanKewarganegaraan(WNA_UJI_KEWARGANEGARAAN))->toThrow(QueryException::class, 'uji_kewarganegaraan_check');
});

it('membuat WNA fiktif yang lengkap tanpa NIK, dan raw() tanpa nomor', function () {
    $karyawan = Employee::factory()->foreigner()->count(20)->create()->fresh();

    expect($karyawan->pluck('passport_number')->unique())->toHaveCount(20)->each->toMatch('/^FIKTIF\d{6}$/')
        ->and($karyawan->pluck('residence_permit_number')->unique())->toHaveCount(20)->each->toMatch('/^FIKTIFIZIN\d{6}$/')
        ->and($karyawan->pluck('nik')->unique()->all())->toBe([null])
        ->and(array_keys(Employee::factory()->foreigner()->raw()))->toBe(['employee_number', 'name', 'user_id', 'nationality']);
});

it('membiarkan kewarganegaraan karyawan lama kosong saat migrasinya naik, dan memintanya saat diubah', function () {
    // Migrasi NPWP ikut turun, supaya urutan kolomnya kembali sama.
    $migrasi = ['--path' => ['database/migrations/2026_12_24_000500_add_nationality_to_employees_table.php',
        'database/migrations/2026_12_31_000200_add_npwp_number_to_employees_table.php']];
    $kolom = Schema::getColumnListing('employees');
    $aturan = fn () => DB::table('pg_constraint')->whereRaw("conrelid = 'employees'::regclass")->orderBy('conname')->pluck('conname')->all();
    $semula = $aturan();
    [$wni, $wna] = [Employee::factory()->create(), Employee::factory()->foreigner()->create()];

    $this->artisan('migrate:rollback', $migrasi)->assertSuccessful();
    expect(array_values(array_diff($kolom, Schema::getColumnListing('employees'))))->toEqualCanonicalizing(['nationality', 'passport_number',
        'passport_number_index', 'residence_permit_number', 'residence_permit_number_index', 'residence_permit_expires_on', 'npwp_number', 'npwp_number_index'])
        ->and(preg_grep('/nationality|passport|permit|citizen|foreigner/', $aturan()))->toBe([])
        ->and(DB::table('employees')->whereNotNull('nik')->pluck('id')->all())->toBe([$wni->id]);

    $this->artisan('migrate', $migrasi)->assertSuccessful();
    expect($aturan())->toBe($semula)
        ->and(Schema::getColumnListing('employees'))->toBe($kolom)
        ->and(DB::table('employees')->whereNull('nationality')->count())->toBe(2)
        ->and(pesanKewarganegaraan([], $wni->fresh()))->toBe('Kewarganegaraan wajib diisi.')
        ->and(pesanKewarganegaraan(['nationality' => 'ID'], $wni->fresh()))->toBeNull()
        ->and($wni->fresh()->nationality)->toBe('ID')
        // Baris yang belum dilengkapi tetap bisa dibaca dan dihapus.
        ->and($wna->fresh()->delete())->toBeTrue();
});
