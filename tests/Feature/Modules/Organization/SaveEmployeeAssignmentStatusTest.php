<?php

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Status yang boleh menyusul status sebelumnya, dan alasan yang boleh menyertainya.
 */

const PESAN_UJI_STATUS = [
    'pertama' => 'Penempatan pertama harus berstatus onboarding dengan alasan penempatan awal.',
    'mulai aktif' => 'Perubahan dari onboarding ke aktif memakai alasan penempatan awal.',
    'penempatan awal' => 'Alasan penempatan awal hanya untuk penempatan pertama dan perubahan dari onboarding ke aktif.',
    'kembali' => 'Karyawan yang sudah aktif tidak bisa kembali ke onboarding.',
    'keluar' => 'Keluar dan batal bergabung dicatat lewat prosesnya sendiri, bukan lewat perubahan penempatan.',
    'sudah keluar' => 'Karyawan ini sudah keluar atau batal bergabung pada tanggal ini.',
    'ganti atasan' => 'Alasan ganti atasan hanya untuk perubahan yang hanya mengganti atasannya. Pilih alasan lain.',
    'jalan lain' => 'Koreksi data dan penugasan sementara dicatat lewat prosesnya sendiri, bukan lewat perubahan penempatan.',
];

beforeEach(function () {
    $this->orang = Employee::factory()->create();
    $this->unit = AlatUjiPenempatan::unit();
    $this->awal = AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement);
    $this->tulis = fn (string $tanggal, AssignmentStatus $status) => in_array($status, [AssignmentStatus::Exited, AssignmentStatus::DidNotJoin], true)
        ? EmployeeAssignment::factory()->exited()->create(['employee_id' => $this->orang, 'effective_from' => $tanggal, 'status' => $status])
        : AlatUjiPenempatan::tulis($this->orang, $tanggal, AlatUjiPenempatan::unit(), ['status' => $status]);
    $this->simpan = fn (string $tanggal, AssignmentStatus $status, ?AssignmentReason $alasan = null, array $isi = []) => AlatUjiPenempatan::simpan(
        $this->orang, $tanggal, [...$this->unit, 'status' => $status, 'reason' => $alasan ?? AssignmentReason::factory()->create(), ...$isi]);
});

it('hanya menerima urutan status yang sah, dengan alasan yang sesuai', function (?string $sebelumnya, string $status, bool $awal, ?string $pesan) {
    $sebelumnya === null || ($this->tulis)('2026-01-01', AssignmentStatus::from($sebelumnya));
    $semula = AlatUjiPenempatan::riwayat($this->orang);
    $simpan = fn () => ($this->simpan)('2026-02-01', AssignmentStatus::from($status), $awal ? $this->awal : null);

    $pesan === null ? $simpan() : expect($simpan)->toThrow(AssignmentRejected::class, PESAN_UJI_STATUS[$pesan]);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe([...$semula, ...($pesan === null ? ["2026-02-01 {$status}"] : [])]);
})->with([
    [null, 'onboarding', true, null],
    [null, 'onboarding', false, 'pertama'],
    [null, 'active', true, 'pertama'],
    [null, 'active', false, 'pertama'],
    ['onboarding', 'active', true, null],
    ['onboarding', 'active', false, 'mulai aktif'],
    ['onboarding', 'onboarding', false, null],
    ['onboarding', 'onboarding', true, 'penempatan awal'],
    ['active', 'active', false, null],
    ['active', 'active', true, 'penempatan awal'],
    ['active', 'onboarding', false, 'kembali'],
    ['active', 'onboarding', true, 'kembali'],
    [null, 'exited', false, 'keluar'],
    ['active', 'exited', false, 'keluar'],
    ['onboarding', 'did_not_join', false, 'keluar'],
    ['exited', 'active', false, 'sudah keluar'],
    ['exited', 'onboarding', true, 'sudah keluar'],
    ['did_not_join', 'active', true, 'sudah keluar'],
    ['did_not_join', 'onboarding', true, 'sudah keluar'],
]);

it('menjadi aktif tanpa mengubah unitnya', function () {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);

    expect(($this->simpan)('2026-02-01', AssignmentStatus::Active, $this->awal)->status)->toBe(AssignmentStatus::Active);
});

it('menolak alasan yang punya prosesnya sendiri', function (AssignmentReasonCode $kode, string $sebelumnya, string $status) {
    ($this->tulis)('2026-01-01', AssignmentStatus::from($sebelumnya));
    // Ganti atasan diterima di sini, tetapi di tes ini unitnya ikut berubah.
    $pesan = match (true) {
        $kode !== AssignmentReasonCode::ManagerChange => 'jalan lain', $sebelumnya !== $status => 'mulai aktif', default => 'ganti atasan',
    };

    expect(fn () => ($this->simpan)('2026-02-01', AssignmentStatus::from($status), AlatUjiPenempatan::alasan($kode)))
        ->toThrow(AssignmentRejected::class, PESAN_UJI_STATUS[$pesan])
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(["2026-01-01 {$sebelumnya}"]);
})->with([AssignmentReasonCode::ManagerChange, AssignmentReasonCode::DataCorrection, AssignmentReasonCode::TemporaryAssignment, AssignmentReasonCode::TemporaryAssignmentEnd])
    ->with([['active', 'active'], ['onboarding', 'onboarding'], ['onboarding', 'active']]);

it('menolak status aktif yang disisipkan sebelum perubahan yang masih mengandalkan onboarding', function (AssignmentStatus $berikutnya) {
    ($this->tulis)('2026-01-01', AssignmentStatus::Onboarding);
    ($this->tulis)('2026-08-17', $berikutnya);
    $sampai = ['confirmedThrough' => new DateTimeImmutable('2026-08-16')];

    expect(fn () => ($this->simpan)('2026-02-01', AssignmentStatus::Active, $this->awal, $sampai))->toThrow(AssignmentRejected::class,
        'Menurut perubahan yang sudah tercatat mulai 17 Agustus 2026, karyawan ini masih onboarding sampai sehari sebelumnya. Koreksi perubahan itu.');

    // Tetap onboarding di antaranya tidak mengubah urutannya.
    ($this->simpan)('2026-02-01', AssignmentStatus::Onboarding, null, $sampai);
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-01 onboarding', "2026-08-17 {$berikutnya->value}"]);
})->with([AssignmentStatus::Onboarding, AssignmentStatus::Active, AssignmentStatus::DidNotJoin]);

it('menerima status aktif yang disisipkan sebelum karyawan keluar', function () {
    ($this->tulis)('2026-01-01', AssignmentStatus::Onboarding);
    ($this->tulis)('2026-08-17', AssignmentStatus::Exited);

    ($this->simpan)('2026-02-01', AssignmentStatus::Active, $this->awal, ['confirmedThrough' => new DateTimeImmutable('2026-08-16')]);
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-01 active', '2026-08-17 exited']);
});
