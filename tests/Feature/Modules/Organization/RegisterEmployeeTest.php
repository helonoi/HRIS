<?php

use App\Models\User;
use App\Modules\Organization\Actions\RegisterEmployee;
use App\Modules\Organization\Actions\RejoinEmployee;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Pendaftaran karyawan baru. Semua nomor dikarang: kode wilayah 99 tidak ada, jadi NIK-nya tidak bisa milik orang sungguhan.
 */

const NIK_UJI_PENDAFTARAN = '9971064506900031';
const WNA_UJI_PENDAFTARAN = ['nationality' => 'JP', 'passport_number' => 'FIKTIFP0031', 'residence_permit_number' => 'FIKTIFIZIN0031', 'residence_permit_expires_on' => '2027-01-31'];
// Awal setiap nama dan nomor di tes ini.
const RAHASIA_UJI_PENDAFTARAN = ['Rahasia', 'EMP 31', 'emp31', '9971064506', '9999988880', 'UJIABC7003', 'FIKTIFP003', 'FIKTIFIZIN', '999999999', '9990000000', '0000000000'];

const PESAN_UJI_MASUK_LAGI = 'NIK ini milik orang yang sudah tercatat keluar atau batal bergabung. Catat lewat proses masuk lagi, bukan sebagai karyawan baru.';

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    $this->daftar = fn (array $isi = []): int => app(RegisterEmployee::class)->handle(...[
        'employeeNumber' => 'EMP 31', 'name' => 'Rahasia Baru', 'numbers' => ['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN],
        'effectiveFrom' => new DateTimeImmutable('2026-07-01'), ...$this->unit, 'recorder' => User::factory()->createQuietly(), 'manager' => ManagerOption::None, ...$isi]);
    $this->isiTabel = fn (): array => array_map(fn (string $tabel) => DB::table($tabel)->orderBy('id')->get()->toArray(), ['employees', 'employee_assignments', 'audits']);

    // Ditolak dengan pesan itu, tanpa data yang tertinggal, dan tanpa nama atau nomor di pesan maupun jejaknya.
    $this->ditolak = function (array $isi, string $jenis, string $pesan) {
        $semula = ($this->isiTabel)();
        // Tanpa ini, PHP bisa membuang atau memotong isi argumen di jejaknya, dan tesnya lulus tanpa memeriksa apa pun.
        $pengaturan = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000'];
        $pengaturan = array_combine(array_keys($pengaturan), array_map(ini_set(...), array_keys($pengaturan), $pengaturan));

        try {
            ($this->daftar)($isi);
        } catch (Throwable $galat) {
            // Panjang argumennya dibatasi saat jejaknya ditulis menjadi teks, bukan saat galatnya terjadi.
            $jejak = (string) $galat;
        } finally {
            array_map(ini_set(...), array_keys($pengaturan), $pengaturan);
        }

        expect($galat ?? null)->toBeInstanceOf($jenis)
            ->and($galat->getMessage())->toBe($pesan)
            ->and($jejak)->toContain('RegisterEmployee', 'SensitiveParameterValue')
            ->and(array_filter(RAHASIA_UJI_PENDAFTARAN, fn (string $satu): bool => str_contains($jejak, $satu)))->toBe([])
            ->and(($this->isiTabel)())->toEqual($semula);
    };
});

it('menyimpan karyawan, identitas, dan penempatan pertamanya, lalu hanya mengembalikan id', function (array $numbers) {
    Event::fake([AssignmentChanged::class]);
    $atasan = AlatUjiPenempatan::tulis(Employee::factory()->create(), '2026-01-01', $this->unit)->employee;

    $id = ($this->daftar)(['numbers' => $numbers, 'manager' => $atasan]);
    $orang = Employee::query()->findOrFail($id);
    $baris = EmployeeAssignment::query()->where('employee_id', $id)->sole();

    expect($id)->toBe(Employee::query()->max('id'))
        ->and([$orang->employee_number, $orang->name, $orang->user_id])->toBe(['EMP 31', 'Rahasia Baru', null])
        ->and(array_map(fn (string $kolom) => $orang->{$kolom}, array_combine(array_keys($numbers), array_keys($numbers))))->toBe($numbers)
        // Nomor BPJS boleh menyusul.
        ->and([$orang->bpjs_health_number, $orang->bpjs_employment_number])->toBe([null, null])
        ->and([$baris->effective_from->format('Y-m-d'), $baris->status, $baris->reason_id, $baris->manager_id])
        ->toBe(['2026-07-01', AssignmentStatus::Onboarding, AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)->id, $atasan->id])
        ->and([$baris->legal_entity_id, $baris->branch_id, $baris->department_id, $baris->position_id])->toBe(array_column($this->unit, 'id'));
    Event::assertDispatchedTimes(AssignmentChanged::class, 1);
})->with(['WNI' => [['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN]], 'WNA tanpa NIK' => [WNA_UJI_PENDAFTARAN]]);

it('tidak meninggalkan apa pun bila salah satu langkahnya gagal', function (Closure $isi, string $jenis, string $pesan) {
    Event::fake([AssignmentChanged::class]);

    ($this->ditolak)($isi->call($this), $jenis, $pesan);
    Event::assertNotDispatched(AssignmentChanged::class);
})->with([
    'nama kosong' => [fn () => ['name' => ' '], NameRejected::class, 'Nama tidak boleh kosong.'],
    'NIK kurang satu angka' => [fn () => ['numbers' => ['nationality' => 'ID', 'nik' => substr(NIK_UJI_PENDAFTARAN, 1)]], EmployeeRejected::class, 'NIK ditolak: harus tepat 16 angka.'],
    'NIK berupa bilangan' => [fn () => ['numbers' => ['nationality' => 'ID', 'nik' => (int) NIK_UJI_PENDAFTARAN]], EmployeeRejected::class, 'NIK ditolak: harus berupa teks.'],
    'WNI tanpa NIK' => [fn () => ['numbers' => ['nationality' => 'ID']], EmployeeRejected::class, 'NIK wajib diisi untuk WNI.'],
    'cabang nonaktif' => [function () {
        $this->unit['branch']->forceFill(['is_active' => false])->save();

        return [];
    }, MasterDataRejected::class, 'Cabang ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.'],
    'jabatan belum bergolongan' => [fn () => ['effectiveFrom' => new DateTimeImmutable('2025-12-31')], AssignmentRejected::class,
        'Jabatan ini belum punya golongan pada tanggal ini. Pilih tanggal lain, atau lengkapi golongan jabatannya.'],
    'atasan tidak bekerja' => [fn () => ['manager' => Employee::factory()->create(['name' => 'Rahasia Atasan'])], AssignmentRejected::class,
        'Atasan yang dipilih tidak bekerja pada tanggal ini. Pilih orang lain, atau tanggal lain.'],
    'tanggal berjam' => [fn () => ['effectiveFrom' => new DateTimeImmutable('2026-07-01 07:00 UTC')], InvalidArgumentException::class,
        'Tanggal berlaku tidak boleh membawa jam: 2026-07-01 07:00:00.000000 UTC'],
    'sesudah semuanya tertulis' => [function () {
        EmployeeAssignment::created(fn () => throw new RuntimeException('Galat uji.'));

        return [];
    }, RuntimeException::class, 'Galat uji.'],
]);

it('batal bersama transaksi pemanggilnya, tanpa mengirim event', function () {
    Event::fake([AssignmentChanged::class]);
    $semula = ($this->isiTabel)();

    DB::beginTransaction();
    ($this->daftar)();
    DB::rollBack();

    expect(($this->isiTabel)())->toEqual($semula);
    Event::assertNotDispatched(AssignmentChanged::class);
});

it('menolak nomor yang sudah dipakai karyawan lain', function (array $milik, array $isi, string $sebutan) {
    $pemilik = Employee::factory()->create(['name' => 'Rahasia Lama', ...$milik]);
    AlatUjiPenempatan::tulis($pemilik, '2026-01-01', $this->unit);

    ($this->ditolak)($isi, EmployeeRejected::class, "{$sebutan} ini sudah dipakai.");
})->with([
    'nomor induk' => [['employee_number' => 'emp31'], [], 'Nomor induk'],
    'NIK' => [['nik' => NIK_UJI_PENDAFTARAN], ['numbers' => ['nationality' => 'ID', 'nik' => '997106 450690 0031']], 'NIK'],
    'BPJS Kesehatan' => [['bpjs_health_number' => '9999988880031'],
        ['numbers' => ['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN, 'bpjs_health_number' => '9999988880031']], 'Nomor BPJS Kesehatan'],
    'BPJS Ketenagakerjaan' => [['bpjs_employment_number' => 'UJIABC70031'],
        ['numbers' => ['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN, 'bpjs_employment_number' => 'UJIABC70031']], 'Nomor BPJS Ketenagakerjaan'],
    'paspor' => [WNA_UJI_PENDAFTARAN, ['numbers' => WNA_UJI_PENDAFTARAN], 'Nomor paspor'],
    'NPWP' => [['npwp_number' => '999999999100031'],
        ['numbers' => ['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN, 'npwp_number' => '0999999999100031']], 'NPWP'],
]);

it('menolak nomor pengisi di kolom NIK dan NPWP', function () {
    // Bukan lewat with(), karena isiannya akan tertulis di jejak galat.
    foreach (['9990000000999000', '0000000000000000', '9990.0000 0099-9000'] as $nomor) {
        ($this->ditolak)(['numbers' => ['nationality' => 'ID', 'nik' => $nomor]], EmployeeRejected::class,
            'NIK ditolak: ini bukan NIK karyawan, isi NIK yang sebenarnya.');
        ($this->ditolak)(['numbers' => ['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN, 'npwp_number' => $nomor]], EmployeeRejected::class,
            'NPWP ditolak: ini bukan NPWP karyawan, kosongkan saja.');
    }
});

it('mengarahkan ke proses masuk lagi bila NIK-nya milik orang yang sudah berhenti', function (string $bentuk, string $berhenti) {
    // Nomor induk lamanya diketik lagi, yang tanpa pemeriksaan ini lebih dulu ditolak sebagai nomor ganda.
    $lama = Employee::factory()->create(['name' => 'Rahasia Lama', 'employee_number' => 'EMP 31', 'nik' => NIK_UJI_PENDAFTARAN]);
    AlatUjiPenempatan::tulis($lama, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);
    EmployeeAssignment::factory()->{$bentuk}()->create(['employee_id' => $lama, 'effective_from' => $berhenti]);

    foreach ([NIK_UJI_PENDAFTARAN, '99.7106 450690-0031'] as $nik) {
        ($this->ditolak)(['numbers' => ['nationality' => 'ID', 'nik' => $nik]], EmployeeRejected::class, PESAN_UJI_MASUK_LAGI);
    }

    // Prosesnya memang menerima orang ini, dan sesudah itu ia karyawan biasa lagi.
    app(RejoinEmployee::class)->handle($lama, new DateTimeImmutable('2027-01-01'), ...$this->unit, recorder: User::factory()->createQuietly(), manager: ManagerOption::None);
    ($this->ditolak)(['employeeNumber' => 'EMP 32'], EmployeeRejected::class, 'NIK ini sudah dipakai.');
})->with(['keluar' => ['exited', '2026-04-01'], 'batal bergabung' => ['didNotJoin', '2026-01-10'], 'keluarnya belum tiba' => ['exited', '2026-12-01']]);

it('tidak mengarahkan ke proses masuk lagi bila keluarnya dibatalkan, atau belum pernah punya penempatan', function (bool $punyaPenempatan) {
    $lama = Employee::factory()->create(['nik' => NIK_UJI_PENDAFTARAN]);

    if ($punyaPenempatan) {
        AlatUjiPenempatan::tulis($lama, '2026-01-01', $this->unit);
        EmployeeAssignment::factory()->exited()->voided()->create(['employee_id' => $lama, 'effective_from' => '2026-04-01']);
    }

    ($this->ditolak)([], EmployeeRejected::class, 'NIK ini sudah dipakai.');
})->with(['keluarnya dibatalkan' => true, 'tanpa penempatan' => false]);

it('mengunci penempatan sebelum menulis karyawannya, supaya dua pendaftaran tidak saling menunggu', function () {
    $perintah = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$perintah) {
        $perintah[] = $sql;
    });
    ($this->daftar)();
    $urutan = fn (string $awal): int => array_key_first(array_filter($perintah, fn (string $sql): bool => str_starts_with($sql, $awal)));

    expect($urutan('LOCK TABLE employee_assignments'))->toBeLessThan($urutan('insert into "employees"'));
});

it('hanya menghasilkan satu karyawan dari dua pendaftaran bersamaan dengan NIK yang sama', function () {
    DB::rollBack();
    DB::transaction(function () {
        AlatUjiPenempatan::unit();
        User::factory()->create();
    });
    $perintah = function (string $nomorInduk): string {
        $satu = fn (string $model): string => "App\Modules\Organization\Models\\{$model}::query()->firstOrFail()";

        // Kunci data pribadi di tes dibuat acak, jadi proses lain harus memakai kunci yang sama untuk mengenali NIK-nya.
        return "config(['pii' => ".var_export(config('pii'), true)."]);
            app(App\Modules\Organization\Actions\RegisterEmployee::class)->handle('{$nomorInduk}', 'Uji', ['nationality' => 'ID', 'nik' => '".NIK_UJI_PENDAFTARAN."'], new DateTimeImmutable('2026-07-01'),
            {$satu('LegalEntity')}, {$satu('Branch')}, {$satu('Department')}, {$satu('Position')}, App\Models\User::query()->firstOrFail(), App\Modules\Organization\Enums\ManagerOption::None);";
    };

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($perintah('EMP 31')), $perintah('EMP 32')))->toBe('EmployeeRejected 0 NIK ini sudah dipakai.')
        ->and(AlatUjiPenempatan::riwayat(Employee::query()->sole()))->toBe(['2026-07-01 onboarding'])
        ->and(EmployeeAssignment::query()->count())->toBe(1);
});

it('memeriksa identitas dengan aturan yang sama tanpa menyimpan apa pun', function () {
    $periksa = fn (array $numbers) => app(RegisterEmployee::class)->checkIdentity('EMP 31', 'Rahasia Baru', $numbers);
    $semula = ($this->isiTabel)();
    $periksa(['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN]);
    expect(($this->isiTabel)())->toEqual($semula);

    // Nomor yang baru diperiksa masih bisa dipakai. Sesudah tersimpan, pemeriksaannya menolak dan menyebut kolomnya.
    ($this->daftar)();
    $semula = ($this->isiTabel)();
    $galat = rescue(fn () => $periksa(['nationality' => 'ID', 'nik' => NIK_UJI_PENDAFTARAN]), fn (Throwable $galat) => $galat, report: false);
    expect([$galat::class, $galat->getMessage(), $galat->column])->toBe([EmployeeRejected::class, 'Nomor induk ini sudah dipakai.', 'employee_number'])
        ->and(($this->isiTabel)())->toEqual($semula)
        // Transaksinya sendiri selesai, jadi perubahan berikutnya tidak ikut dibatalkan.
        ->and(DB::transactionLevel())->toBe(1);
});
