<?php

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Alasan yang diperiksa terhadap golongan jabatan semula dan jabatan tujuan pada tanggal mulai perubahan.
 */

const PESAN_UJI_ALASAN = [
    'promotion' => 'Promosi harus ke jabatan dengan golongan yang lebih tinggi.',
    'demotion' => 'Demosi harus ke jabatan dengan golongan yang lebih rendah.',
    'transfer' => 'Mutasi harus ke jabatan dengan golongan yang sama.',
    'legal_entity_change' => 'Pindah badan hukum harus ke badan hukum yang berbeda.',
];

beforeEach(function () {
    $this->orang = Employee::factory()->create();
    $this->badan = LegalEntity::factory()->create();
    $this->unit = AlatUjiPenempatan::unit($this->badan, 20);
    $this->pindah = fn (Position $jabatan, ?AssignmentReasonCode $kode, array $isi = [], string $tanggal = '2026-02-01') => AlatUjiPenempatan::simpan($this->orang, $tanggal, [
        ...$this->unit, 'position' => $jabatan, 'reason' => $kode === null ? AssignmentReason::factory()->create() : AlatUjiPenempatan::alasan($kode), ...$isi]);
    // Alasan yang diterima untuk jabatan itu. Setiap percobaan memakai tanggal yang sama, jadi yang diterima langsung dibatalkan.
    $this->diterima = function (Position $jabatan, array $isi = [], string $tanggal = '2026-02-01'): array {
        return array_values(array_filter(array_keys(PESAN_UJI_ALASAN), function (string $kode) use ($jabatan, $isi, $tanggal): bool {
            try {
                ($this->pindah)($jabatan, AssignmentReasonCode::from($kode), $isi, $tanggal);
            } catch (AssignmentRejected $galat) {
                expect($galat->getMessage())->toStartWith(PESAN_UJI_ALASAN[$kode]);

                return false;
            }

            AlatUjiPenempatan::berlaku($this->orang)->get()->last()->forceFill(['voided_at' => now()])->save();

            return true;
        }));
    };
    $this->golongan = fn (Position $jabatan, int $urutan, string $tanggal) => PositionGrade::factory()->for($jabatan)
        ->for(JobGrade::factory()->state(['rank' => $urutan]))->create(['effective_from' => $tanggal]);
});

it('memeriksa promosi, demosi, dan mutasi terhadap golongan, dan pindah badan hukum terhadap badan hukumnya', function (int $urutan, bool $badanLain, array $diterima) {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit);
    $tujuan = AlatUjiPenempatan::unit($badanLain ? null : $this->badan, $urutan);

    expect(($this->diterima)($tujuan['position'], $tujuan))->toBe($diterima);
})->with([
    'naik' => [21, false, ['promotion']],
    'turun' => [19, false, ['demotion']],
    'tetap' => [20, false, ['transfer']],
    'naik di badan hukum lain' => [21, true, ['promotion', 'legal_entity_change']],
    'turun di badan hukum lain' => [19, true, ['demotion', 'legal_entity_change']],
    'tetap di badan hukum lain' => [20, true, ['transfer', 'legal_entity_change']],
]);

it('tidak memberi syarat golongan untuk reorganisasi dan alasan buatan HR', function (int $urutan) {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit);
    $jabatan = AlatUjiPenempatan::jabatan($this->badan, $urutan);

    ($this->pindah)($jabatan, AssignmentReasonCode::Reorganization);
    ($this->pindah)($this->unit['position'], null, tanggal: '2026-03-01');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-02-01 active', '2026-03-01 active']);
})->with([19, 21]);

it('membaca kedua golongan pada tanggal mulai perubahan', function () {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit);
    $jabatan = AlatUjiPenempatan::jabatan($this->badan, 30);
    // Jabatan semula naik golongan pada 1 Februari, dan jabatan tujuan turun pada 1 April.
    ($this->golongan)($this->unit['position'], 40, '2026-02-01');
    ($this->golongan)($jabatan, 10, '2026-04-01');
    ($this->golongan)($this->unit['position'], 5, '2026-05-01');

    expect(($this->diterima)($jabatan, tanggal: '2026-01-31'))->toBe(['promotion'])
        ->and(($this->diterima)($jabatan, tanggal: '2026-02-01'))->toBe(['demotion'])
        ->and(($this->diterima)($jabatan, tanggal: '2026-04-30'))->toBe(['demotion'])
        ->and(($this->diterima)($jabatan, tanggal: '2026-05-01'))->toBe(['promotion']);
});

it('tidak membaca kenaikan golongan jabatan itu sendiri sebagai promosi', function () {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit);
    ($this->golongan)($this->unit['position'], 40, '2026-02-01');

    // Hanya cabangnya yang berubah.
    expect(($this->diterima)($this->unit['position'], ['branch' => AlatUjiPenempatan::unit($this->badan)['branch']]))->toBe(['transfer']);
});

it('membandingkan dengan golongan jabatan asli selama penugasan sementara', function () {
    // Bertugas di jabatan bergolongan 20, sedangkan jabatan aslinya 10.
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, [
        'reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::TemporaryAssignment)->id,
        'original_position_id' => AlatUjiPenempatan::jabatan($this->badan, 10)->id,
    ]);

    expect(($this->diterima)(AlatUjiPenempatan::jabatan($this->badan, 15)))->toBe(['promotion']);
});

it('membandingkan dengan penempatan tepat sebelumnya, dan tidak memeriksa ulang alasan perubahan berikutnya', function () {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit);
    $desember = AlatUjiPenempatan::unit($this->badan, 30);
    AlatUjiPenempatan::tulis($this->orang, '2026-12-01', $desember, ['reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Promotion)->id]);

    // Sesudah sisipan ini, promosi per 1 Desember sebenarnya turun golongan.
    $puncak = AlatUjiPenempatan::jabatan($this->badan, 40);
    ($this->pindah)($puncak, AssignmentReasonCode::Promotion, ['confirmedThrough' => new DateTimeImmutable('2026-11-30')], '2026-11-01');

    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('position_id')->all())->toBe([$this->unit['position']->id, $puncak->id, $desember['position']->id]);
});

it('menolak alasan yang bergantung pada golongan bila golongan jabatan semula belum berlaku', function () {
    $unit = [...$this->unit, 'position' => AlatUjiPenempatan::jabatan($this->badan, 25, '2026-06-01')];
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $unit);

    foreach ([AssignmentReasonCode::Promotion, AssignmentReasonCode::Demotion, AssignmentReasonCode::Transfer] as $kode) {
        expect(fn () => ($this->pindah)($this->unit['position'], $kode))->toThrow(AssignmentRejected::class, 'Golongan jabatan semula belum berlaku pada tanggal ini');
    }

    ($this->pindah)($this->unit['position'], AssignmentReasonCode::Reorganization);
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-02-01 active']);
});

it('memeriksa golongan juga selama masih onboarding', function () {
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);

    expect(($this->diterima)(AlatUjiPenempatan::jabatan($this->badan, 21), ['status' => AssignmentStatus::Onboarding]))->toBe(['promotion']);
});
