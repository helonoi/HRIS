<?php

use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Aturan yang hanya dimiliki NPWP. Yang sama dengan nomor lain diuji di EmployeeIdentityTest.
 *
 * Semua nomor dikarang: awalan 999999999 tidak lolos digit pemeriksa NPWP, dan kode wilayah 99 tidak ada di NIK.
 */

const NPWP_UJI_15 = '999999999100051';
const NPWP_UJI_16 = '0999999999100051';
const NIK_UJI_NPWP = '9971064506900051';
const NPWP_SAMA_DENGAN_NIK = 'NPWP ini sama dengan NIK karyawan ini. Kosongkan NPWP-nya.';

/** Pesan penolakan SaveEmployee, yang sudah dipastikan tidak mengirim atau menampilkan nomornya. Null bila diterima. */
function pesanNpwp(array $numbers, ?Employee $karyawan = null): ?string
{
    $kiriman = '';
    DB::connection()->beforeExecuting(function (string $sql, array $isian) use (&$kiriman) {
        $kiriman .= $sql.json_encode($isian, JSON_THROW_ON_ERROR);
    });
    // Tanpa ini, PHP bisa membuang atau memotong isi argumen di jejaknya, dan tesnya lulus tanpa memeriksa apa pun.
    $pengaturan = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000'];
    $pengaturan = array_combine(array_keys($pengaturan), array_map(ini_set(...), array_keys($pengaturan), $pengaturan));

    try {
        app(SaveEmployee::class)->handle($karyawan->employee_number ?? 'EMP 51', 'Uji Satu', null, $karyawan ?? new Employee, $numbers);
    } catch (EmployeeRejected $galat) {
        // Tanpa jejak tes ini sendiri, karena isian dari with() memang tertulis di sana.
        $jejak = (string) strstr((string) $galat, 'pesanNpwp(', true);
    } finally {
        array_map(ini_set(...), array_keys($pengaturan), $pengaturan);
    }

    $nomor = [NPWP_UJI_15, NIK_UJI_NPWP, ...array_filter($numbers, fn (?string $isi): bool => strlen((string) $isi) > 2)];
    expect($jejak ?? 'SaveEmployee')->toContain('SaveEmployee')
        ->and(array_filter($nomor, fn (string $satu): bool => str_contains($kiriman.($jejak ?? ''), $satu)))->toBe([]);

    return isset($galat) ? $galat->getMessage() : null;
}

it('menemukan NPWP lewat bentuk 15 maupun 16 digitnya, tanpa mengubah yang tersimpan', function (string $tersimpan) {
    $karyawan = Employee::factory()->create(['npwp_number' => $tersimpan]);
    Employee::factory()->withNpwp()->create();

    foreach ([NPWP_UJI_15, NPWP_UJI_16, '99.999.999.9-100.051', '0999 9999 9910 0051'] as $dicari) {
        expect(Employee::whereEncrypted('npwp_number', $dicari)->pluck('id')->all())->toBe([$karyawan->id]);
    }

    expect($karyawan->fresh()->npwp_number)->toBe($tersimpan);
})->with([NPWP_UJI_15, NPWP_UJI_16]);

it('tetap menemukannya setelah index dihitung ulang, tanpa mengubah cara menghitung index nomor lain', function () {
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->maintenanceMode()->activate([]);
    $karyawan = Employee::factory()->foreigner()->create(['nik' => NIK_UJI_NPWP, 'npwp_number' => NPWP_UJI_15]);
    config(['pii.index_key' => AlatUjiKunciKolom::kunci()]);
    expect(Employee::whereEncrypted('npwp_number', NPWP_UJI_15)->exists())->toBeFalse();

    expect(AlatUjiKunciKolom::jalankan('data-pribadi:hitung-ulang-index')[1])->toContain('employees.npwp_number: 1 dihitung ulang')
        ->and(AlatUjiKunciKolom::jalankan('data-pribadi:periksa')[1])->toContain('employees.npwp_number: 1 cocok')
        ->and(Employee::whereEncrypted('npwp_number', NPWP_UJI_16)->sole()->npwp_number)->toBe(NPWP_UJI_15);

    $baris = (array) DB::table('employees')->sole();
    foreach (['nik' => 'nik', 'bpjs_health_number' => 'bpjs_health', 'bpjs_employment_number' => 'bpjs_employment',
        'passport_number' => 'passport', 'residence_permit_number' => 'residence_permit'] as $kolom => $jenis) {
        expect($baris["{$kolom}_index"])->toBe(new PiiCipher()->blindIndex($jenis, $karyawan->{$kolom}));
    }
});

it('menolak NPWP yang sudah dipakai walau jumlah digitnya berbeda', function (string $milik, string $ketikan) {
    Employee::factory()->create(['npwp_number' => $milik]);
    $lain = Employee::factory()->create();

    expect(pesanNpwp([...AlatUjiOrganisasi::wni(), 'npwp_number' => $ketikan]))->toBe('NPWP ini sudah dipakai.')
        ->and(pesanNpwp(['npwp_number' => $ketikan], $lain))->toBe('NPWP ini sudah dipakai.')
        ->and(Employee::query()->whereNotNull('npwp_number')->count())->toBe(1);
})->with([[NPWP_UJI_15, NPWP_UJI_16], [NPWP_UJI_16, NPWP_UJI_15], [NPWP_UJI_16, '99.999.999.9-100.051']]);

it('menolak NPWP yang sama dengan NIK orang itu, dari sisi mana pun yang diubah', function () {
    $nik = ['nationality' => 'ID', 'nik' => NIK_UJI_NPWP];
    $wna = fn (array $isi) => Employee::factory()->foreigner()->create($isi);

    expect(pesanNpwp([...$nik, 'npwp_number' => NIK_UJI_NPWP]))->toBe(NPWP_SAMA_DENGAN_NIK)
        ->and(pesanNpwp(['npwp_number' => '9971.0645 0690-0051'], $lama = Employee::factory()->create(['nik' => NIK_UJI_NPWP])))->toBe(NPWP_SAMA_DENGAN_NIK)
        ->and($lama->fresh()->npwp_number)->toBeNull()
        ->and($lama->delete())->toBeTrue()
        ->and(pesanNpwp(['nik' => NIK_UJI_NPWP], $orang = $wna(['npwp_number' => NIK_UJI_NPWP])))->toBe(NPWP_SAMA_DENGAN_NIK)
        ->and($orang->fresh()->nik)->toBeNull()
        // Setelah mendapat NIK, WNA mengosongkan NPWP-nya dalam penyimpanan yang sama.
        ->and(pesanNpwp(['nik' => NIK_UJI_NPWP, 'npwp_number' => null], $orang->fresh()))->toBeNull()
        ->and([$orang->fresh()->nik, $orang->fresh()->npwp_number])->toBe([NIK_UJI_NPWP, null])
        // Bentuk 15 digitnya juga dikenali.
        ->and(pesanNpwp(['nik' => NPWP_UJI_16], $wna(['npwp_number' => NPWP_UJI_15])))->toBe(NPWP_SAMA_DENGAN_NIK);
});

it('menerima NPWP yang berbeda dari NIK, dan bisa mengubah data lain sesudahnya', function () {
    $karyawan = Employee::factory()->create(['nik' => NIK_UJI_NPWP]);

    expect(pesanNpwp(['npwp_number' => NPWP_UJI_15], $karyawan))->toBeNull()
        ->and(pesanNpwp([], $karyawan->fresh()))->toBeNull()
        // Mengganti jumlah digitnya bukan nomor ganda.
        ->and(pesanNpwp(['npwp_number' => NPWP_UJI_16], $karyawan->fresh()))->toBeNull()
        ->and($karyawan->fresh()->npwp_number)->toBe(NPWP_UJI_16);
});

it('tetap bisa mengubah data lain bila nomor lamanya tidak terbuka', function () {
    $karyawan = Employee::factory()->create(['nik' => NIK_UJI_NPWP, 'npwp_number' => NPWP_UJI_15])->fresh();
    config(['pii.key' => AlatUjiKunciKolom::kunci()]);

    expect(pesanNpwp(['bpjs_health_number' => null], $karyawan))->toBeNull()->and($karyawan->fresh()->bpjs_health_number)->toBeNull();
});

it('tetap bisa mengubah NIK atau NPWP bila yang satunya tidak terbuka, dan tetap menolak yang sama', function (string $rusak, string $lain) {
    // NPWP-nya juga berkode wilayah 99, karena bergantian dipakai sebagai NIK.
    $nomor = ['nik' => NIK_UJI_NPWP, 'npwp_number' => '9971074507900052'];
    $karyawan = Employee::factory()->create($nomor);
    $sandiLain = AlatUjiKunciKolom::denganKunci(['key' => AlatUjiKunciKolom::kunci()], fn () => new PiiCipher()->encrypt($nomor[$rusak]));
    DB::table('employees')->update([$rusak => $sandiLain]);

    expect(pesanNpwp([$lain => $nomor[$rusak]], $karyawan->fresh()))->toBe(NPWP_SAMA_DENGAN_NIK)
        ->and(pesanNpwp([$rusak => $nomor[$lain]], $karyawan->fresh()))->toBe(NPWP_SAMA_DENGAN_NIK)
        ->and(DB::table('employees')->value($rusak))->toBe($sandiLain)
        ->and(pesanNpwp([$lain => '9971084508900053'], $karyawan->fresh()))->toBeNull()
        ->and($karyawan->fresh()->{$lain})->toBe('9971084508900053')
        // Yang rusak bisa ditimpa, juga dengan nomor yang sama.
        ->and(pesanNpwp([$rusak => $nomor[$rusak]], $karyawan->fresh()))->toBeNull()
        ->and($karyawan->fresh()->{$rusak})->toBe($nomor[$rusak]);
})->with(['NIK rusak' => ['nik', 'npwp_number'], 'NPWP rusak' => ['npwp_number', 'nik']]);

it('menolak nomor pengisi di kolom NPWP dan NIK, juga untuk orang pertama yang memakainya', function (string $ketikan) {
    $wna = Employee::factory()->foreigner()->create();

    foreach (['npwp_number' => 'NPWP ditolak: ini bukan NPWP karyawan, kosongkan saja.', 'nik' => 'NIK ditolak: ini bukan NIK karyawan, isi NIK yang sebenarnya.'] as $kolom => $pesan) {
        expect(pesanNpwp([...AlatUjiOrganisasi::wni(), $kolom => $ketikan]))->toBe($pesan)
            ->and(pesanNpwp([$kolom => $ketikan], $wna->fresh()))->toBe($pesan)
            ->and(Employee::whereEncrypted($kolom, $ketikan)->exists())->toBeFalse();
    }
})->with(['9990000000999000', '9990.0000 0099-9000', '0000000000000000', '0000 0000 0000 0000']);

it('membuat NPWP fiktif hanya bila diminta, dalam bentuk 15 maupun 16 digit', function (int $digit, string $pola) {
    $karyawan = Employee::factory()->withNpwp($digit)->count(20)->create()->fresh();

    expect($karyawan->pluck('npwp_number')->unique())->toHaveCount(20)->each->toMatch($pola)
        ->and(Employee::factory()->create()->fresh()->npwp_number)->toBeNull()
        ->and(Employee::factory()->foreigner()->create()->fresh()->npwp_number)->toBeNull()
        ->and(Employee::factory()->withNpwp()->create(['npwp_number' => null])->fresh()->npwp_number)->toBeNull()
        ->and(array_keys(Employee::factory()->withNpwp()->raw()))->not->toContain('npwp_number');
})->with([[15, '/^999999999\d{6}$/'], [16, '/^0999999999\d{6}$/']]);

it('menghapus kolom, index, dan CHECK NPWP saat migrasinya turun, lalu memasangnya lagi', function () {
    $migrasi = ['--path' => 'database/migrations/2026_12_31_000200_add_npwp_number_to_employees_table.php'];
    $susunan = fn (): array => [
        ...Schema::getColumnListing('employees'),
        ...DB::table('pg_constraint')->whereRaw("conrelid = 'employees'::regclass")->orderBy('conname')->pluck('conname'),
        ...DB::table('pg_indexes')->where('tablename', 'employees')->orderBy('indexname')->pluck('indexname'),
    ];
    Employee::factory()->withNpwp()->create();
    $naik = $susunan();
    $npwp = preg_grep('/npwp/', $naik);

    $this->artisan('migrate:rollback', $migrasi)->assertSuccessful();
    expect($npwp)->toHaveCount(7)->and($susunan())->toBe(array_values(array_diff($naik, $npwp)));

    $this->artisan('migrate', $migrasi)->assertSuccessful();
    expect($susunan())->toBe($naik)->and(DB::table('employees')->whereNull('npwp_number')->count())->toBe(1);
});
