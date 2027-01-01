<?php

use App\Models\User;
use App\Modules\Organization\Actions\RejoinEmployee;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Contracts\EmploymentPeriod;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Masuk lagi, dan daftar masa kerja. Riwayat contohnya: onboarding 1 Januari, aktif 1 Februari, dan hari terakhir kerjanya
 * 31 Maret 2026.
 */

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    $this->atasan = Employee::factory()->create();
    AlatUjiPenempatan::tulis($this->atasan, '2026-01-01', $this->unit);
    $this->orang = Employee::factory()->create();
    $this->berhenti = fn (string $tanggal, string $bentuk = 'exited') => EmployeeAssignment::factory()->{$bentuk}()->create(['employee_id' => $this->orang, 'effective_from' => $tanggal]);
    $this->onboarding = fn (string $tanggal) => AlatUjiPenempatan::tulis($this->orang, $tanggal, $this->unit, ['status' => AssignmentStatus::Onboarding, 'manager_id' => $this->atasan->id]);
    ($this->onboarding)('2026-01-01');
    AlatUjiPenempatan::tulis($this->orang, '2026-02-01', $this->unit, ['manager_id' => $this->atasan->id]);
    $this->keluar = ($this->berhenti)('2026-04-01');
    $this->masukLagi = fn (string $tanggal, array $isi = [], ?Employee $orang = null) => app(RejoinEmployee::class)->handle(...[
        'employee' => $orang ?? $this->orang, 'effectiveFrom' => new DateTimeImmutable($tanggal), ...$this->unit,
        'recorder' => User::factory()->createQuietly(), 'manager' => ManagerOption::None, ...$isi]);
    // Tiga tanggal tiap masa kerja: masuk, aktif, dan hari terakhir.
    $this->masaKerja = fn (): array => array_map(fn (EmploymentPeriod $satu): array => array_map(
        fn (?DateTimeImmutable $tanggal): ?string => $tanggal?->format('Y-m-d'), array_values(get_object_vars($satu))), app(EmployeeAssignments::class)->employmentPeriods($this->orang->id));
    $this->ditolak = function (Closure $perintah, string $pesan) {
        $semula = DB::table('employee_assignments')->orderBy('id')->get()->toArray();
        expect($perintah)->toThrow(AssignmentRejected::class, $pesan)->and(DB::table('employee_assignments')->orderBy('id')->get()->toArray())->toEqual($semula);
    };
});

it('mencatat masuk lagi dengan karyawan dan nomor induk yang sama, sebagai masa kerja kedua', function () {
    $karyawan = DB::table('employees')->orderBy('id')->get()->toArray();
    $awal = AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement);
    // Unit dan golongan yang sama persis dengan masa kerja sebelumnya tetap diterima.
    $hasil = ($this->masukLagi)('2026-07-01');

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-01 active', '2026-04-01 exited', '2026-07-01 onboarding'])
        ->and(EmployeeAssignment::query()->findOrFail($hasil->assignmentId)->reason_id)->toBe($awal->id)
        // Atasan lamanya tidak ikut tersalin.
        ->and($hasil->managerId)->toBeNull()
        ->and(DB::table('employees')->orderBy('id')->get()->toArray())->toEqual($karyawan)
        ->and(($this->masaKerja)())->toBe([['2026-01-01', '2026-02-01', '2026-03-31'], ['2026-07-01', null, null]]);

    AlatUjiPenempatan::simpan($this->orang, '2026-08-01', [...$this->unit, 'reason' => $awal, 'manager' => $this->atasan]);
    expect(($this->masaKerja)()[1])->toBe(['2026-07-01', '2026-08-01', null]);
});

it('menolak masuk lagi yang tidak sah', function (string $tanggal, string $pesan, ?string $sudah = null) {
    $sudah === null || ($this->masukLagi)($sudah);

    ($this->ditolak)(fn () => ($this->masukLagi)($tanggal), $pesan);
})->with([
    'masih bekerja' => ['2026-03-31', 'Masuk lagi hanya untuk karyawan yang sudah keluar atau batal bergabung pada tanggal ini.'],
    'hari pertama tidak bekerja' => ['2026-04-01', 'Ini hari pertama karyawan ini tidak bekerja, jadi paling cepat ia masuk lagi besoknya.'],
    'sebelum penempatan pertama' => ['2025-12-01', 'Tanggal ini sebelum penempatan pertama karyawan ini'],
    'sudah masuk lagi' => ['2026-08-01', 'Masuk lagi hanya untuk', '2026-07-01'],
    'sudah tercatat akan masuk lagi' => ['2026-06-01', 'Karyawan ini sudah tercatat masuk lagi mulai 1 Juli 2026. Koreksi penempatan itu.', '2026-07-01'],
]);

it('menolak masuk lagi untuk yang belum pernah punya penempatan', function () {
    ($this->ditolak)(fn () => ($this->masukLagi)('2026-07-01', orang: Employee::factory()->create()), 'Masuk lagi hanya untuk');
});

it('memeriksa atasan di masa kerja yang baru', function () {
    ($this->ditolak)(fn () => ($this->masukLagi)('2026-07-01', ['manager' => Employee::factory()->create()]), 'Atasan yang dipilih tidak bekerja pada tanggal ini.');

    // Bekas bawahannya masih menunjuk ke dia, karena belum punya pengganti.
    $bawahan = Employee::factory()->create();
    AlatUjiPenempatan::tulis($bawahan, '2026-01-01', $this->unit, ['manager_id' => $this->orang->id]);
    ($this->ditolak)(fn () => ($this->masukLagi)('2026-07-01', ['manager' => $bawahan]), 'Rantai atasan karyawan ini melingkar mulai 1 Juli 2026');

    expect(($this->masukLagi)('2026-07-01', ['manager' => $this->atasan])->managerId)->toBe($this->atasan->id);
});

it('mengoreksi penempatan masuk lagi, selama masih sesudah tanggal keluarnya', function () {
    ($this->masukLagi)('2026-07-01', ['manager' => $this->atasan]);
    $baris = AlatUjiPenempatan::berlaku($this->orang)->get()->last();
    AlatUjiPenempatan::tulis($this->orang, '2026-08-01', $this->unit);
    $sampai = ['confirmedThrough' => new DateTimeImmutable('2026-07-31')];

    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($baris, $sampai, '2026-04-01'), 'Ini hari pertama karyawan ini tidak bekerja');
    expect(AlatUjiPenempatan::koreksi($baris, [...$sampai, ...AlatUjiPenempatan::unit()], '2026-06-15')->managerId)->toBe($this->atasan->id)
        ->and(($this->masaKerja)()[1])->toBe(['2026-06-15', '2026-08-01', null]);
});

it('menolak koreksi yang memindahkan penempatan ke sesudah tanggal keluar berikutnya', function () {
    $pesan = 'Karyawan ini sudah keluar atau batal bergabung pada tanggal ini.';
    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi(AlatUjiPenempatan::berlaku($this->orang)->firstOrFail(), tanggal: '2026-07-01'), $pesan);

    // Penempatan masuk lagi pun tidak boleh melompati tanggal keluar masa kerjanya sendiri.
    $masukLagi = ($this->onboarding)('2026-07-01');
    AlatUjiPenempatan::tulis($this->orang, '2026-08-01', $this->unit);
    ($this->berhenti)('2026-10-01');
    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($masukLagi, tanggal: '2026-11-01'), $pesan);
});

it('tidak menghitung batal bergabung sebagai masa kerja', function () {
    ($this->masukLagi)('2026-07-01');
    ($this->berhenti)('2026-07-10', 'didNotJoin');
    expect(($this->masaKerja)())->toBe([['2026-01-01', '2026-02-01', '2026-03-31']]);

    // Sesudah batal bergabung pun ia bisa masuk lagi, lalu keluar selama onboarding.
    ($this->masukLagi)('2026-09-01');
    ($this->berhenti)('2026-09-11');
    expect(($this->masaKerja)())->toBe([['2026-01-01', '2026-02-01', '2026-03-31'], ['2026-09-01', null, '2026-09-10']]);

    // Dicatat paling akhir, tetapi berlaku sebelum tanggal keluarnya.
    AlatUjiPenempatan::simpan($this->orang, '2026-09-05', [...$this->unit, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement), 'confirmedThrough' => new DateTimeImmutable('2026-09-10')]);
    expect(($this->masaKerja)()[1])->toBe(['2026-09-01', '2026-09-05', '2026-09-10']);
});

it('menyambung masa kerjanya lagi bila tanggal keluarnya dibatalkan', function () {
    app(VoidEmployeeAssignment::class)->handle($this->keluar);

    expect(($this->masaKerja)())->toBe([['2026-01-01', '2026-02-01', null]]);
});

it('membedakan karyawan tanpa masa kerja dari yang tidak ada', function () {
    $layanan = app(EmployeeAssignments::class);
    $dibatalkan = EmployeeAssignment::factory()->voided()->create()->employee_id;

    expect($layanan->employmentPeriods(Employee::factory()->create()->id))->toBe([])
        ->and($layanan->employmentPeriods($dibatalkan))->toBe([])
        ->and(fn () => $layanan->employmentPeriods(0))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0');
});

it('hanya menerima satu dari dua pencatatan masuk lagi yang bersamaan', function () {
    DB::rollBack();
    $orang = DB::transaction(function (): Employee {
        $orang = AlatUjiPenempatan::tulis(Employee::factory()->create(), '2026-01-01', AlatUjiPenempatan::unit())->employee;
        EmployeeAssignment::factory()->exited()->create(['employee_id' => $orang, 'effective_from' => '2026-04-01']);

        return $orang;
    });
    $perintah = function (string $tanggal) use ($orang): string {
        $satu = fn (string $model): string => "App\Modules\Organization\Models\\{$model}::query()->firstOrFail()";

        return "app(App\Modules\Organization\Actions\RejoinEmployee::class)->handle(App\Modules\Organization\Models\Employee::findOrFail({$orang->id}), new DateTimeImmutable('{$tanggal}'),
            {$satu('LegalEntity')}, {$satu('Branch')}, {$satu('Department')}, {$satu('Position')}, App\Models\User::query()->firstOrFail(), App\Modules\Organization\Enums\ManagerOption::None);";
    };

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($perintah('2026-07-01')), $perintah('2026-06-01')))->toStartWith('AssignmentRejected 0 Karyawan ini sudah tercatat masuk lagi mulai 1 Juli 2026.')
        ->and(AlatUjiPenempatan::riwayat($orang))->toBe(['2026-01-01 active', '2026-04-01 exited', '2026-07-01 onboarding']);
});
