<?php

use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_UJI_NOMOR_INDUK = '9971084508900031';

/** CHECK yang menolak nomor induk ini lewat SQL, atau null bila diterima. */
function penolakNomorInduk(string $nomor): ?string
{
    return AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->insert(AlatUjiOrganisasi::barisKaryawan(['employee_number' => $nomor])));
}

it('menolak nomor induk yang persis 16 angka, tanpa mengirim atau menampilkannya', function (string $nomor) {
    $karyawan = Employee::factory()->create(['employee_number' => 'EMP 01']);
    [$jumlahKueri, $semula] = [0, ini_set('zend.exception_ignore_args', '0')];
    DB::connection()->beforeExecuting(function () use (&$jumlahKueri) {
        $jumlahKueri++;
    });

    foreach ([new Employee, $karyawan] as $tujuan) {
        $galat = null;

        try {
            app(SaveEmployee::class)->handle($nomor, 'Uji Satu', null, $tujuan);
        } catch (EmployeeRejected $galat) {
        }

        $jejak = array_filter($galat?->getTrace() ?? [], fn (array $baris) => ($baris['class'] ?? '') === SaveEmployee::class);

        expect($galat?->getMessage())->toBe('Nomor induk ini tampak seperti NIK. Isi NIK di kolomnya sendiri.')
            ->and(array_values($jejak)[0]['args'][0])->toBeInstanceOf(SensitiveParameterValue::class);
    }

    ini_set('zend.exception_ignore_args', (string) $semula);

    expect($jumlahKueri)->toBe(0)
        ->and($karyawan->employee_number)->toBe('EMP 01')
        ->and(penolakNomorInduk(trim($nomor)))->toBe('employees_employee_number_digits_check');
})->with([
    'tanpa pemisah' => NIK_UJI_NOMOR_INDUK,
    'spasi' => ' 997108 450890 0031 ',
    'titik' => '99.7108.450890.0031.',
    'tanda hubung' => '-997108-450890--0031',
    'campuran' => '99.71-08 4508.90-0031',
]);

it('menerima nomor induk lain yang mirip', function (string $nomor) {
    expect(app(SaveEmployee::class)->handle($nomor, 'Uji Satu', null, numbers: AlatUjiOrganisasi::wni())->fresh()->employee_number)->toBe($nomor);
    Employee::query()->delete();
    expect(penolakNomorInduk($nomor))->toBeNull();
})->with([
    '15 angka' => '997108450890003',
    '15 angka dengan pemisah' => '997108-450890.003',
    '17 angka' => '99710845089000310',
    '17 angka dengan pemisah' => '997108 450890 00310',
    'huruf di depan' => 'A971084508900031',
    'huruf di tengah' => '99710845O8900031',
    'huruf di belakang' => '997108450890003X',
    'huruf beraksen' => '997108450890003é',
    'huruf dan 16 angka' => 'EMP 9971084508900031',
]);

it('mengabaikan karakter pemisah yang sama di SaveEmployee dan CHECK', function () {
    // ASCII, tanda baca umum, dan karakter tak terlihat. Penolakan nama kosong berarti nomor induknya diterima.
    $kode = [...range(0x01, 0x17F), ...range(0x2000, 0x206F), 0x180E, 0x2212, 0x2E3A, 0x3000, 0xFE0F, 0xFE58, 0xFE63, 0xFEFF, 0xFF0D, 0xFF0E, 0xE0020];
    [$beda, $diterima] = [[], ''];

    foreach (array_map(mb_chr(...), $kode) as $karakter) {
        $nomor = substr_replace(NIK_UJI_NOMOR_INDUK, $karakter, 6, 0);

        try {
            app(SaveEmployee::class)->handle($nomor, '', null);
        } catch (NameRejected) {
            $diterima .= $karakter;
        } catch (EmployeeRejected) {
        }

        DB::table('employees')->delete();

        if (str_ends_with($diterima, $karakter) !== (penolakNomorInduk($nomor) === null)) {
            $beda[] = sprintf('U+%04X', mb_ord($karakter));
        }
    }

    // Yang diterima: tanda baca ASCII selain titik dan tanda hubung, huruf, dan angka ketujuh belas.
    expect($beda)->toBe([])
        ->and($diterima)->toBe(implode(array_map(chr(...), array_diff(range(0x21, 0x7E), [ord('.'), ord('-')]))));
});

it('melepas CHECK nomor induk saat migrasinya turun, lalu memasangnya lagi', function () {
    $migrasi = ['--path' => 'database/migrations/2026_12_24_000401_reject_nik_as_employee_number.php'];

    $this->artisan('migrate:rollback', $migrasi)->assertSuccessful();
    expect(penolakNomorInduk(NIK_UJI_NOMOR_INDUK))->toBeNull();
    DB::table('employees')->delete();

    $this->artisan('migrate', $migrasi)->assertSuccessful();
    expect(penolakNomorInduk(NIK_UJI_NOMOR_INDUK))->toBe('employees_employee_number_digits_check');
});
