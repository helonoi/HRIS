<?php

use App\Models\User;
use App\Modules\Organization\Actions\SaveTemporaryAssignment;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Penugasan sementara. Orangnya aktif sejak 1 Januari 2026 di jabatan bergolongan 10, lalu bertugas di jabatan bergolongan
 * 20 dari 1 sampai 31 Maret. Memindahkan tanggal selesai dan keluar di tengahnya diuji di MoveTemporaryAssignmentEndTest.
 */

beforeEach(function () {
    $this->badan = LegalEntity::factory()->create();
    [$this->unit, $this->tugas] = [AlatUjiPenempatan::unit($this->badan, 10), AlatUjiPenempatan::unit(urutan: 20)];
    [$this->atasan, $this->orang] = [Employee::factory()->create(), Employee::factory()->create()];
    AlatUjiPenempatan::tulis($this->atasan, '2026-01-01', $this->unit);
    $this->semula = AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['manager_id' => $this->atasan->id]);
    $this->tugaskan = fn (string $mulai = '2026-03-01', string $selesai = '2026-03-31', array $isi = []): AssignmentSnapshot => app(SaveTemporaryAssignment::class)->handle(...[
        'employee' => $this->orang, 'effectiveFrom' => new DateTimeImmutable($mulai), 'lastDay' => new DateTimeImmutable($selesai), ...$this->tugas,
        'recorder' => User::factory()->createQuietly(),
        'seenAssignmentId' => AlatUjiPenempatan::berlaku($this->orang)->where('effective_from', '<=', $mulai)->get()->last()?->id, ...$isi]);
    $this->pada = fn (string $hari): ?AssignmentSnapshot => app(EmployeeAssignments::class)->on($this->orang->id, new DateTimeImmutable($hari));
    $this->ditolak = function (Closure $perintah, string $pesan, string $galat = AssignmentRejected::class) {
        $isi = fn (): array => [DB::table('employee_assignments')->orderBy('id')->get()->toArray(), DB::table('audits')->count()];
        $semula = $isi();
        expect($perintah)->toThrow($galat, $pesan)->and($isi())->toEqual($semula);
    };
});

it('membaca jabatan dan golongan yang benar sebelum, selama, dan sesudah penugasan', function (string $mulai, string $selesai) {
    $pencatat = User::factory()->createQuietly();
    $hasil = ($this->tugaskan)($mulai, $selesai, ['recorder' => $pencatat]);
    $sebelum = date('Y-m-d', strtotime("{$mulai} -1 day"));
    $kembali = date('Y-m-d', strtotime("{$selesai} +1 day"));
    $isi = fn (string $hari): array => [($this->pada)($hari)->positionId, ($this->pada)($hari)->branchId, ($this->pada)($hari)->grade->rank, ($this->pada)($hari)->managerId];
    $semula = [$this->unit['position']->id, $this->unit['branch']->id, 10, $this->atasan->id];
    // Golongannya tetap 10, walau jabatan sementaranya 20.
    $selama = [$this->tugas['position']->id, $this->tugas['branch']->id, 10, $this->atasan->id];

    expect(array_map($isi, [$sebelum, $mulai, $selesai, $kembali, '2099-12-31']))->toBe([$semula, $selama, $selama, $semula, $semula])
        ->and($hasil->effectiveThrough->format('Y-m-d'))->toBe($selesai)
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', "{$mulai} active", "{$kembali} active"])
        ->and(AlatUjiPenempatan::berlaku($this->orang)->get()->slice(1)->values()->map(fn ($baris) => [$baris->original_position_id, $baris->reason_id, $baris->recorder_id])->all())->toBe([
            [$this->unit['position']->id, AlatUjiPenempatan::alasan(AssignmentReasonCode::TemporaryAssignment)->id, $pencatat->id],
            [null, AlatUjiPenempatan::alasan(AssignmentReasonCode::TemporaryAssignmentEnd)->id, $pencatat->id],
        ]);
})->with(['sebulan' => ['2026-03-01', '2026-03-31'], 'sehari' => ['2026-03-01', '2026-03-01'], 'melewati tahun' => ['2027-12-01', '2028-02-29']]);

it('memakai atasan lain selama penugasan, lalu kembali ke atasan semula', function () {
    $pengganti = Employee::factory()->create();
    AlatUjiPenempatan::tulis($pengganti, '2026-01-01', $this->unit);
    $atasan = fn (): array => [($this->pada)('2026-03-31')->managerId, ($this->pada)('2026-04-01')->managerId];

    ($this->tugaskan)(isi: ['manager' => $pengganti]);
    expect($atasan())->toBe([$pengganti->id, $this->atasan->id]);

    app(VoidEmployeeAssignment::class)->handle(AlatUjiPenempatan::berlaku($this->orang)->get()[1]);
    ($this->tugaskan)(isi: ['manager' => ManagerOption::None]);
    expect($atasan())->toBe([null, $this->atasan->id]);
});

it('menolak penugasan yang tidak sah tanpa mengubah apa pun', function (string $mulai, string $selesai, string $pesan, ?Closure $siapkan = null, string $galat = AssignmentRejected::class) {
    $isi = $siapkan?->call($this) ?? [];

    ($this->ditolak)(fn () => ($this->tugaskan)($mulai, $selesai, $isi), $pesan, $galat);
})->with([
    'selesai sebelum mulai' => ['2026-03-02', '2026-03-01', 'Tanggal selesai penugasan tidak boleh sebelum tanggal mulainya.'],
    'sebelum penempatan pertama' => ['2025-12-01', '2025-12-31', 'Tanggal ini sebelum penempatan pertama karyawan ini'],
    'sama dengan tanggal penempatannya' => ['2026-01-01', '2026-01-31', 'Penempatan karyawan ini sudah diubah pada tanggal yang sama.'],
    'belum punya penempatan' => ['2026-03-01', '2026-03-31', 'Penugasan sementara hanya untuk karyawan yang sudah aktif pada tanggal ini.', fn () => ['employee' => Employee::factory()->create(), 'seenAssignmentId' => null]],
    'masih onboarding' => ['2026-03-01', '2026-03-31', 'Penugasan sementara hanya untuk karyawan yang sudah aktif', function () {
        $baru = Employee::factory()->create();

        return ['employee' => $baru, 'seenAssignmentId' => AlatUjiPenempatan::tulis($baru, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding])->id];
    }],
    'sudah keluar' => ['2026-03-01', '2026-03-31', 'Karyawan ini sudah keluar', fn () => tap([], fn () => EmployeeAssignment::factory()->exited()->create(['employee_id' => $this->orang, 'effective_from' => '2026-02-01']))],
    'halamannya basi' => ['2026-03-01', '2026-03-31', 'sudah berubah sejak halaman dibuka', fn () => ['seenAssignmentId' => null]],
    'unit dan atasannya sama' => ['2026-03-01', '2026-03-31', 'Tidak ada yang berubah dari penempatan sebelumnya.', fn () => $this->unit],
    'cabang nonaktif' => ['2026-03-01', '2026-03-31', 'Cabang ini nonaktif', fn () => tap([], fn () => $this->tugas['branch']->forceFill(['is_active' => false])->save()), MasterDataRejected::class],
    'ada perubahan di tengahnya' => ['2026-03-01', '2026-03-31', 'Sudah ada perubahan lain mulai 15 Maret 2026', fn () => tap([], fn () => AlatUjiPenempatan::tulis($this->orang, '2026-03-15', $this->tugas))],
    'ada perubahan di hari kembalinya' => ['2026-03-01', '2026-03-31', 'Sudah ada perubahan lain mulai 1 April 2026', fn () => tap([], fn () => AlatUjiPenempatan::tulis($this->orang, '2026-04-01', $this->tugas))],
]);

it('menolak tanggal yang membawa jam', function () {
    expect(fn () => ($this->tugaskan)('2026-03-01', '2026-03-31 17:00:00'))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam');
});

it('menolak penugasan yang bertumpuk, dan menerima yang berurutan', function () {
    ($this->tugaskan)();

    foreach (['2026-03-01', '2026-03-02', '2026-03-31'] as $mulai) {
        ($this->ditolak)(fn () => ($this->tugaskan)($mulai, '2026-05-31'), 'Karyawan ini sudah bertugas sementara pada tanggal ini, dan penugasan tidak bisa bertumpuk.');
    }
    ($this->ditolak)(fn () => ($this->tugaskan)('2026-02-01', '2026-02-28'), 'Sudah ada perubahan lain mulai 1 Maret 2026');

    ($this->tugaskan)('2026-02-01', '2026-02-27');
    ($this->tugaskan)('2026-04-02', '2026-04-30');
    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('effective_from')->map->format('m-d')->all())->toBe(['01-01', '02-01', '02-28', '03-01', '04-01', '04-02', '05-01'])
        ->and(array_map(fn (string $hari): int => ($this->pada)($hari)->positionId, ['2026-02-28', '2026-04-01', '2026-05-01']))->toBe(array_fill(0, 3, $this->unit['position']->id));
});

it('menolak perubahan lain yang memisahkan penugasan dari baris kembalinya', function (Closure $perintah, string $pesan) {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-10', $this->unit, ['reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Reorganization)->id]);
    ($this->tugaskan)();
    $baris = AlatUjiPenempatan::berlaku($this->orang)->get()->all();

    ($this->ditolak)(fn () => $perintah->call($this, ...$baris), $pesan);
})->with([
    'di tengah' => [fn () => AlatUjiPenempatan::simpan($this->orang, '2026-03-15', $this->unit), 'Karyawan ini bertugas sementara mulai 1 Maret 2026 sampai 31 Maret 2026. Percepat tanggal selesainya atau batalkan penugasan itu lebih dulu'],
    'tepat sebelumnya' => [fn () => AlatUjiPenempatan::simpan($this->orang, '2026-02-01', $this->tugas), 'Sesudah tanggal ini ada penugasan sementara mulai 1 Maret 2026'],
    'mengoreksi penempatan semula' => [fn ($awal, $semula) => AlatUjiPenempatan::koreksi($semula, $this->tugas), 'Sesudah tanggal ini ada penugasan sementara mulai 1 Maret 2026'],
    'mengoreksi penempatan semula ke sesudahnya' => [fn ($awal, $semula) => AlatUjiPenempatan::koreksi($semula, $this->tugas, '2026-05-01'), 'Sesudah tanggal ini ada penugasan sementara'],
    'mengoreksi penempatan lain ke tengahnya' => [fn ($awal) => AlatUjiPenempatan::koreksi($awal, $this->tugas, '2026-03-15'), 'Karyawan ini bertugas sementara mulai 1 Maret 2026'],
    'mengoreksi penugasannya' => [fn ($awal, $semula, $tugas) => AlatUjiPenempatan::koreksi($tugas, $this->unit), 'Penugasan sementara tidak bisa dikoreksi di sini.'],
    'mengoreksi baris kembali' => [fn ($awal, $semula, $tugas, $kembali) => AlatUjiPenempatan::koreksi($kembali, $this->tugas), 'Ini akhir sebuah penugasan sementara.'],
    'membatalkan penempatan semula' => [fn ($awal, $semula) => app(VoidEmployeeAssignment::class)->handle($semula), 'Sesudah tanggal ini ada penugasan sementara mulai 1 Maret 2026'],
    'membatalkan baris kembali' => [fn ($awal, $semula, $tugas, $kembali) => app(VoidEmployeeAssignment::class)->handle($kembali), 'Ini akhir sebuah penugasan sementara. Ubah tanggal selesainya, atau batalkan penugasannya.'],
]);

it('menerima perubahan lain sesudah penugasannya selesai', function () {
    ($this->tugaskan)();
    AlatUjiPenempatan::simpan($this->orang, '2026-04-02', $this->tugas);

    expect(array_map(fn (string $hari): int => ($this->pada)($hari)->grade->rank, ['2026-03-31', '2026-04-01', '2026-04-02']))->toBe([10, 10, 20]);
});

it('membatalkan penugasan bersama baris kembalinya, bukan perubahan sesudahnya', function () {
    ($this->tugaskan)();
    AlatUjiPenempatan::simpan($this->orang, '2026-05-01', $this->tugas);
    app(VoidEmployeeAssignment::class)->handle(AlatUjiPenempatan::berlaku($this->orang)->get()[1]);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-05-01 active'])
        ->and(($this->pada)('2026-03-15')->assignmentId)->toBe($this->semula->id);
});

it('menolak penugasan yang membentuk lingkaran atasan, walau hanya selama penugasannya', function () {
    // Atasannya sendiri menjadi bawahan orang ini hanya di bulan April.
    AlatUjiPenempatan::gantiAtasan($this->orang, ManagerOption::None, '2026-02-01');
    AlatUjiPenempatan::gantiAtasan($this->atasan, $this->orang, '2026-04-01');

    ($this->ditolak)(fn () => ($this->tugaskan)('2026-03-01', '2026-04-10', ['manager' => $this->atasan]), 'Rantai atasan karyawan ini melingkar mulai 1 April 2026');
    ($this->tugaskan)('2026-03-01', '2026-03-31', ['manager' => $this->atasan]);
    expect(AlatUjiPenempatan::riwayat($this->orang))->toHaveCount(4);
});

it('mengirim satu event untuk kedua baris, sejak hari pertama penugasan', function () {
    $terkirim = [];
    Event::listen(function (AssignmentChanged $event) use (&$terkirim) {
        $terkirim[] = [$event->employeeId, $event->effectiveFrom->format('Y-m-d H:i')];
    });

    ($this->tugaskan)();
    expect($terkirim)->toBe([[$this->orang->id, '2026-03-01 00:00']]);
});
