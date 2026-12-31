<?php

use App\Models\User;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membuat karyawan dengan atau tanpa akun login, dengan spasi dirapikan', function () {
    $akun = User::factory()->create();
    $simpan = app(SaveEmployee::class);
    $berakun = $simpan->handle("\tEMP  01 ", " Uji\u{00A0} Satu\n", $akun, numbers: AlatUjiOrganisasi::wni())->fresh();
    $tanpaAkun = $simpan->handle('EMP 02', 'Uji Satu', null, numbers: AlatUjiOrganisasi::wni())->fresh();

    expect([$berakun->employee_number, $berakun->name, $berakun->user_id, $berakun->user->is($akun)])->toBe(['EMP 01', 'Uji Satu', $akun->id, true])
        ->and([$tanpaAkun->employee_number, $tanpaAkun->name, $tanpaAkun->user_id])->toBe(['EMP 02', 'Uji Satu', null]);
});

it('menolak nomor induk yang sudah dipakai, saat menambah maupun mengubah', function (string $nomor) {
    $simpan = app(SaveEmployee::class);
    $simpan->handle('Uji Satu', 'Rahasia Satu', null, numbers: AlatUjiOrganisasi::wni());
    $lain = $simpan->handle('Uji Dua', 'Rahasia Dua', null, numbers: AlatUjiOrganisasi::wni());

    expect(fn () => $simpan->handle($nomor, 'Rahasia Tiga', null, numbers: AlatUjiOrganisasi::wni()))->toThrow(EmployeeRejected::class, 'Nomor induk ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nomor, 'Rahasia Dua', null, $lain))->toThrow(EmployeeRejected::class, 'Nomor induk ini sudah dipakai.')
        ->and(Employee::query()->orderBy('id')->pluck('employee_number')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with([...AlatUjiOrganisasi::NAMA_KEMBAR, 'tanpa spasi' => 'UJISATU', 'spasi di tempat lain' => 'U ji Sat u']);

it('mengizinkan mengganti huruf dan spasi pada nomor induk sendiri', function () {
    $karyawan = Employee::factory()->create(['employee_number' => 'emp 01']);

    expect(app(SaveEmployee::class)->handle('EMP01', 'Uji Satu', null, $karyawan)->fresh()->employee_number)->toBe('EMP01');
});

it('menolak akun login yang sudah terhubung ke karyawan lain, saat menambah maupun mengubah', function () {
    $akun = User::factory()->create();
    $simpan = app(SaveEmployee::class);
    $simpan->handle('EMP 01', 'Rahasia Satu', $akun, numbers: AlatUjiOrganisasi::wni());
    $lain = $simpan->handle('EMP 02', 'Rahasia Dua', null, numbers: AlatUjiOrganisasi::wni());

    $pesan = 'Akun login ini sudah terhubung ke karyawan lain.';
    expect(fn () => $simpan->handle('EMP 03', 'Rahasia Tiga', $akun, numbers: AlatUjiOrganisasi::wni()))->toThrow(EmployeeRejected::class, $pesan)
        ->and(fn () => $simpan->handle('EMP 02', 'Rahasia Dua', $akun, $lain))->toThrow(EmployeeRejected::class, $pesan)
        ->and(Employee::query()->orderBy('id')->pluck('user_id')->all())->toBe([$akun->id, null]);
});

it('menolak nomor induk dan akun ganda yang ditulis langsung lewat SQL', function () {
    $akun = User::factory()->create();
    Employee::factory()->for($akun)->create(['employee_number' => 'Uji Satu']);
    $tulis = fn (array $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->insert(AlatUjiOrganisasi::barisKaryawan($isi)));

    expect($tulis(['employee_number' => 'UJISATU']))->toBe('employees_employee_number_unique')
        ->and($tulis(['user_id' => $akun->id]))->toBe('employees_user_id_unique')
        ->and($tulis(['user_id' => User::factory()->create()->id]))->toBeNull();
});

it('tidak menyebut pelanggaran unik lain sebagai nomor induk atau akun ganda', function () {
    $baru = (new Employee)->forceFill(['id' => Employee::factory()->create()->id]);

    expect(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, $baru, AlatUjiOrganisasi::wni()))
        ->toThrow(UniqueConstraintViolationException::class, 'employees_pkey');
});

it('menolak nomor induk dan nama yang kosong', function (string $kosong) {
    $simpan = app(SaveEmployee::class);

    expect(fn () => $simpan->handle($kosong, 'Uji Satu', null))->toThrow(NameRejected::class, 'Nomor induk tidak boleh kosong.')
        ->and(fn () => $simpan->handle('EMP 01', $kosong, null))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(Employee::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nomor induk dan nama 150 karakter, juga lewat SQL', function (string $kolom, string $sebutan) {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $simpan = fn (string $isi) => app(SaveEmployee::class)->handle(...array_values([...['employee_number' => 'EMP 01', 'name' => 'Uji Satu'], $kolom => $isi]), user: null, numbers: AlatUjiOrganisasi::wni());
    $tulis = fn (string $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->insert(AlatUjiOrganisasi::barisKaryawan([$kolom => $isi])));

    expect(fn () => $simpan($lebih))->toThrow(NameRejected::class, "{$sebutan} paling panjang 150 karakter.")
        ->and($tulis($lebih))->toBe("employees_{$kolom}_check")
        ->and($simpan($pas)->fresh()->{$kolom})->toBe($pas);
})->with([['employee_number', 'Nomor induk'], ['name', 'Nama']]);

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel karyawan', function (string $kolom) {
    // Baris ujinya memakai nomor induk yang sama dan tanpa NIK. Keduanya kembali bersama transaksi tes.
    DB::statement('DROP INDEX employees_employee_number_unique');
    DB::statement('ALTER TABLE employees DROP CONSTRAINT employees_citizen_nik_check');
    $baris = Employee::factory()->raw();
    $tulis = fn (string $isi) => AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->insert([...$baris, $kolom => $isi]));

    expect(AlatUjiOrganisasi::bedaDenganCheck('employees', $baris, "employees_{$kolom}_check", $kolom))->toBe([])
        ->and($tulis(''))->toBe("employees_{$kolom}_check")
        ->and($tulis('Uji  Satu'))->toBe("employees_{$kolom}_check");
})->with(['employee_number', 'name']);

it('menolak menghapus akun yang masih terhubung sampai hubungannya dilepas', function () {
    $akun = User::factory()->create();
    $karyawan = app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', $akun, numbers: AlatUjiOrganisasi::wni());
    $hapus = fn () => AlatUjiOrganisasi::penolak(fn () => DB::table('users')->delete($akun->id));

    expect($hapus())->toBe('employees_user_id_foreign')
        ->and($karyawan->fresh()->user_id)->toBe($akun->id);

    app(SaveEmployee::class)->handle('EMP 01', 'Uji Satu', null, $karyawan);
    expect($hapus())->toBeNull()
        ->and($akun->fresh())->toBeNull()
        ->and($karyawan->fresh()->user_id)->toBeNull();
});

it('mencatat nomor induk dan id akun di riwayat perubahan, tetapi namanya tidak pernah', function () {
    [$akun, $akunLain] = User::factory()->count(2)->create();
    $simpan = app(SaveEmployee::class);
    $karyawan = $simpan->handle('EMP 01', 'Rahasia Satu', $akun, numbers: AlatUjiOrganisasi::wni());
    $simpan->handle('EMP 02', 'Rahasia Dua', $akunLain, $karyawan);
    $karyawan->increment('user_id', 0, ['name' => 'Rahasia Tiga']);
    $karyawan->delete();
    // Jalur lain yang juga dicatat AuditsSafely.
    $lain = Employee::factory()->make(['employee_number' => 'EMP 03', 'name' => 'Rahasia Empat']);
    $lain->saveOrIgnore();

    $samar = ['name' => '[BERUBAH]'];
    $milikWna = ['nationality', 'passport_number', 'passport_number_index', 'residence_permit_number', 'residence_permit_number_index', 'residence_permit_expires_on'];
    // Tercatat saat dibuat dan dihapus, juga bila kosong. Saat diubah, hanya bila nomornya ikut berubah.
    $semua = [...$samar, ...array_fill_keys(['nik', 'nik_index', 'bpjs_health_number', 'bpjs_health_number_index', 'bpjs_employment_number', 'bpjs_employment_number_index',
        'npwp_number', 'npwp_number_index', ...$milikWna], '[BERUBAH]')];
    expect(AlatUjiOrganisasi::riwayat($karyawan))->toEqual([
        ['created', [], ['employee_number' => 'EMP 01', 'user_id' => $akun->id, ...$semua]],
        ['updated', ['employee_number' => 'EMP 01', 'user_id' => $akun->id, ...$samar], ['employee_number' => 'EMP 02', 'user_id' => $akunLain->id, ...$samar]],
        ['updated', ['user_id' => $akunLain->id, ...$samar], ['user_id' => $akunLain->id, ...$samar]],
        ['deleted', ['employee_number' => 'EMP 02', 'user_id' => $akunLain->id, ...$semua], []],
    ])->and(AlatUjiOrganisasi::riwayat($lain))->toEqual([['created', [], ['employee_number' => 'EMP 03', 'user_id' => null, ...$semua]]])
        ->and(DB::scalar("select string_agg(audits::text, ' ') from audits"))->toContain('EMP 01')->not->toContain('Rahasia');
});

it('tidak menulis nama di pesan maupun jejak galat', function (Closure $gagal) {
    Employee::factory()->for(User::factory()->create(['id' => 7001]))->create(['id' => 7001, 'employee_number' => 'EMP 01', 'name' => 'Rahasia Satu']);

    // Tanpa ini, PHP bisa membuang isi argumen dari jejaknya, dan tesnya lulus tanpa memeriksa apa pun.
    $semula = ini_set('zend.exception_ignore_args', '0');

    try {
        DB::transaction(fn () => $gagal(app(SaveEmployee::class)));
    } catch (Throwable $galat) {
    } finally {
        ini_set('zend.exception_ignore_args', (string) $semula);
    }

    // Teksnya memuat pesan dan jejak, termasuk milik exception sebelumnya.
    expect((string) ($galat ?? ''))->toContain('SaveEmployee')->not->toContain('Rahasia');
})->with([
    'nomor induk ganda' => [fn (SaveEmployee $simpan) => $simpan->handle('EMP 01', 'Rahasia Dua', null, numbers: AlatUjiOrganisasi::wni())],
    'akun ganda' => [fn (SaveEmployee $simpan) => $simpan->handle('EMP 02', 'Rahasia Dua', User::query()->sole(), numbers: AlatUjiOrganisasi::wni())],
    'pelanggaran unik lain' => [fn (SaveEmployee $simpan) => $simpan->handle('EMP 02', 'Rahasia Dua', null, (new Employee)->forceFill(['id' => 7001]), AlatUjiOrganisasi::wni())],
    'nama terlalu panjang' => [fn (SaveEmployee $simpan) => $simpan->handle('EMP 02', str_repeat('Rahasia ', 20), null)],
    'nama rusak' => [fn (SaveEmployee $simpan) => $simpan->handle('EMP 02', "Rahasia\xFF", null)],
]);

it('menolak semua aksi atas karyawan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(Employee::class))->toBe([]);
});

it('membuat lagi tabel karyawan setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('employees'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('employees'))->toBeTrue();
});
