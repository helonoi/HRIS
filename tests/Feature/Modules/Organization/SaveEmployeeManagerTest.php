<?php

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Atasan yang dipilih, dikosongkan, atau dibiarkan saat menyimpan penempatan. Bentuk lingkarannya sendiri diuji di
 * ManagerChainTest, dan dua penyimpanan yang bersamaan di SaveEmployeeAssignmentConcurrencyTest.
 */

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    // Karyawan yang bekerja sejak 1 Januari 2026 di unit yang sama.
    $this->bekerja = fn (?Employee $atasan = null, AssignmentStatus $status = AssignmentStatus::Active): Employee => tap(Employee::factory()->create(),
        fn (Employee $baru) => AlatUjiPenempatan::tulis($baru, '2026-01-01', $this->unit, ['manager_id' => $atasan?->id, 'status' => $status]));
    $this->keluar = fn (Employee $siapa, string $tanggal) => EmployeeAssignment::factory()->exited()->create(['employee_id' => $siapa, 'effective_from' => $tanggal]);
    [$this->atasan, $this->lain] = [($this->bekerja)(), ($this->bekerja)()];
    $this->orang = ($this->bekerja)($this->atasan);
    $this->atasanTersimpan = fn (): array => AlatUjiPenempatan::berlaku($this->orang)->pluck('manager_id')->all();
    $this->ganti = fn (Employee|ManagerOption $atasan, array $isi = [], string $tanggal = '2026-02-01') => AlatUjiPenempatan::gantiAtasan($this->orang, $atasan, $tanggal, $isi);
});

it('membedakan atasan yang diganti, dikosongkan, dan tidak disentuh', function () {
    $semula = $this->atasan->id;
    $pindah = ['reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Reorganization)];
    $unitLain = AlatUjiPenempatan::unit();

    expect(($this->ganti)($this->lain)->managerId)->toBe($this->lain->id)
        ->and(($this->ganti)(ManagerOption::None, tanggal: '2026-03-01')->managerId)->toBeNull()
        ->and(($this->ganti)($this->atasan, tanggal: '2026-04-01')->managerId)->toBe($semula)
        ->and(($this->ganti)(ManagerOption::Unchanged, [...$pindah, ...$unitLain], '2026-05-01')->managerId)->toBe($semula)
        // Tanpa isian atasan sama sekali.
        ->and(AlatUjiPenempatan::simpan($this->orang, '2026-06-01', [...$pindah, ...$this->unit])->managerId)->toBe($semula)
        ->and(($this->atasanTersimpan)())->toBe([$semula, $this->lain->id, null, $semula, $semula, $semula]);
});

it('menerima penempatan pertama dengan dan tanpa atasan', function () {
    $awal = [...$this->unit, 'status' => AssignmentStatus::Onboarding, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)];
    $simpan = fn (array $isi): ?int => AlatUjiPenempatan::simpan(Employee::factory()->create(), '2026-02-01', [...$awal, ...$isi])->managerId;

    expect($simpan(['manager' => $this->atasan]))->toBe($this->atasan->id)
        ->and($simpan(['manager' => ManagerOption::None]))->toBeNull()
        ->and($simpan([]))->toBeNull();
});

it('hanya menerima atasan yang bekerja pada tanggal mulainya', function () {
    ($this->keluar)($this->lain, '2026-04-01');
    $onboarding = ($this->bekerja)(status: AssignmentStatus::Onboarding);
    $batal = ($this->bekerja)(status: AssignmentStatus::Onboarding);
    EmployeeAssignment::factory()->didNotJoin()->create(['employee_id' => $batal, 'effective_from' => '2026-02-01']);
    $belumMulai = Employee::factory()->create();
    AlatUjiPenempatan::tulis($belumMulai, '2026-02-01', $this->unit, ['voided_at' => now()]);
    AlatUjiPenempatan::tulis($belumMulai, '2026-04-02', $this->unit);

    foreach ([$this->lain, $batal, $belumMulai, Employee::factory()->create()] as $satu) {
        expect(fn () => ($this->ganti)($satu, tanggal: '2026-04-01'))
            ->toThrow(AssignmentRejected::class, 'Atasan yang dipilih tidak bekerja pada tanggal ini. Pilih orang lain, atau tanggal lain.');
    }

    ($this->ganti)($this->lain, tanggal: '2026-03-31');
    ($this->ganti)($onboarding, tanggal: '2026-04-01');
    ($this->ganti)($belumMulai, tanggal: '2026-04-02');
    expect(($this->atasanTersimpan)())->toBe([$this->atasan->id, $this->lain->id, $onboarding->id, $belumMulai->id]);
});

it('tetap menyalin atasan yang sudah keluar bila tidak disentuh, tetapi menolaknya bila dipilih', function () {
    ($this->keluar)($this->atasan, '2026-02-01');
    $isi = [...AlatUjiPenempatan::unit(), 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Reorganization)];

    expect(fn () => ($this->ganti)($this->atasan, $isi))->toThrow(AssignmentRejected::class, 'Atasan yang dipilih tidak bekerja')
        // Yang dibaca modul lain kosong, tetapi barisnya tetap menyimpan siapa yang perlu digantikan.
        ->and(($this->ganti)(ManagerOption::Unchanged, $isi)->managerId)->toBeNull()
        ->and(($this->atasanTersimpan)())->toBe([$this->atasan->id, $this->atasan->id]);
});

it('menolak karyawan menjadi atasannya sendiri, juga di penempatan pertama', function () {
    $pesan = 'Karyawan tidak bisa menjadi atasannya sendiri. Pilih orang lain.';
    $baru = Employee::factory()->create();
    $awal = [...$this->unit, 'status' => AssignmentStatus::Onboarding, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)];

    expect(fn () => ($this->ganti)($this->orang))->toThrow(AssignmentRejected::class, $pesan)
        ->and(fn () => AlatUjiPenempatan::simpan($baru, '2026-02-01', [...$awal, 'manager' => $baru]))->toThrow(AssignmentRejected::class, $pesan);
});

it('menolak lingkaran lewat tiga orang yang baru terjadi di masa depan, tanpa meninggalkan apa pun', function () {
    $bawahan = ($this->bekerja)($this->orang);
    // Bawahan itu baru menjadi atasannya atasan mulai 1 September.
    AlatUjiPenempatan::tulis($this->atasan, '2026-09-01', $this->unit, ['manager_id' => $this->lain->id]);
    AlatUjiPenempatan::tulis($this->lain, '2026-06-01', $this->unit, ['manager_id' => $bawahan->id]);
    AlatUjiPenempatan::tulis($this->orang, '2026-03-01', $this->unit);
    $isi = fn (): array => [EmployeeAssignment::query()->count(), DB::table('audits')->count()];
    $semula = $isi();

    expect(fn () => ($this->ganti)($this->atasan, tanggal: '2026-04-01'))->toThrow(AssignmentRejected::class, 'Rantai atasan karyawan ini melingkar mulai 1 September 2026, '
        .'karena salah satu atasan di atasnya juga menjadi bawahannya. Pilih atasan lain, atau ubah dulu atasan orang di atasnya.')
        ->and($isi())->toBe($semula);

    // Berhenti sehari sebelum lingkarannya mulai.
    AlatUjiPenempatan::tulis($this->orang, '2026-09-01', $this->unit);
    ($this->ganti)($this->atasan, ['confirmedThrough' => new DateTimeImmutable('2026-08-31')], '2026-04-01');
    expect(($this->atasanTersimpan)())->toBe([$this->atasan->id, null, $this->atasan->id, null]);
});

it('menerima alasan yang sesuai bila hanya atasannya yang berubah', function (?AssignmentReasonCode $kode, ?string $pesan) {
    $alasan = ['reason' => $kode === null ? AssignmentReason::factory()->create() : AlatUjiPenempatan::alasan($kode)];

    foreach (['2026-02-01' => $this->lain, '2026-03-01' => ManagerOption::None] as $tanggal => $atasan) {
        $simpan = fn () => ($this->ganti)($atasan, $alasan, $tanggal);
        $pesan === null ? $simpan() : expect($simpan)->toThrow(AssignmentRejected::class, $pesan);
    }

    expect(($this->atasanTersimpan)())->toBe([$this->atasan->id, ...($pesan === null ? [$this->lain->id, null] : [])]);
})->with([
    [AssignmentReasonCode::ManagerChange, null],
    [AssignmentReasonCode::Reorganization, null],
    [null, null],
    [AssignmentReasonCode::Transfer, 'Hanya atasannya yang berubah, jadi ini bukan mutasi. Pakai alasan ganti atasan.'],
    [AssignmentReasonCode::Promotion, 'Promosi harus ke jabatan dengan golongan yang lebih tinggi.'],
    [AssignmentReasonCode::Demotion, 'Demosi harus ke jabatan dengan golongan yang lebih rendah.'],
    [AssignmentReasonCode::LegalEntityChange, 'Pindah badan hukum harus ke badan hukum yang berbeda.'],
    [AssignmentReasonCode::InitialPlacement, 'Alasan penempatan awal hanya untuk'],
]);

it('menolak alasan ganti atasan bila unitnya berubah, dan menerima mutasi yang sekaligus mengganti atasan', function () {
    $cabang = ['branch' => AlatUjiPenempatan::unit($this->unit['legalEntity'])['branch']];

    foreach ([$this->lain, ManagerOption::Unchanged] as $atasan) {
        expect(fn () => ($this->ganti)($atasan, $cabang))->toThrow(AssignmentRejected::class, 'Alasan ganti atasan hanya untuk perubahan yang hanya mengganti atasannya. Pilih alasan lain.');
    }

    expect(($this->ganti)($this->lain, [...$cabang, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Transfer)])->managerId)->toBe($this->lain->id);
});

it('menganggap tidak ada yang berubah bila atasannya tetap sama', function () {
    $pesan = 'Tidak ada yang berubah dari penempatan sebelumnya.';

    foreach ([ManagerOption::Unchanged, $this->atasan] as $sama) {
        expect(fn () => ($this->ganti)($sama))->toThrow(AssignmentRejected::class, $pesan);
    }

    expect(fn () => AlatUjiPenempatan::gantiAtasan($this->lain, ManagerOption::None, '2026-02-01'))->toThrow(AssignmentRejected::class, $pesan);
});

it('sama dengan hitungan per hari pada ratusan penyimpanan acak', function () {
    $orang = [$this->atasan, $this->lain, $this->orang, ($this->bekerja)(), ($this->bekerja)(), ($this->bekerja)()];
    $benih = random_int(1, PHP_INT_MAX);
    $acak = new Randomizer(new Mt19937($benih));
    $pilih = fn (array $isi) => $isi[$acak->getInt(0, count($isi) - 1)];
    $hari = array_map(fn (int $urutan): string => CarbonImmutable::parse('2026-01-01')->addDays($urutan)->format('Y-m-d'), range(1, 40));
    ($this->keluar)($orang[5], $keluarSejak = $hari[20]);
    $hasil = ['diterima' => 0, 'tidak bekerja' => 0, 'melingkar' => 0];

    for ($i = 0; $i < 5000 && array_sum($hasil) < 200; $i++) {
        [$siapa, $tanggal, $atasan] = [$pilih($orang), $pilih($hari), $pilih([ManagerOption::None, ...$orang])];
        [$sebelumnya, $sesudahnya] = AlatUjiPenempatan::berlaku($siapa)->get()->partition(fn (EmployeeAssignment $satu): bool => $satu->effective_from->format('Y-m-d') <= $tanggal);
        $lama = $sebelumnya->last();
        $idAtasan = $atasan instanceof Employee ? $atasan->id : null;

        // Penolakan lain, yang sudah diuji di tempat lain.
        if ($lama->effective_from->format('Y-m-d') === $tanggal || $lama->status === AssignmentStatus::Exited || $lama->manager_id === $idAtasan || $idAtasan === $siapa->id) {
            continue;
        }

        DB::beginTransaction();
        AlatUjiPenempatan::tulis($siapa, $tanggal, $this->unit, ['manager_id' => $idAtasan]);
        $melingkar = AlatUjiPenempatan::hariMelingkar($siapa->id, ['2026-01-01', ...$hari]);
        DB::rollBack();
        $harapan = match (true) {
            $atasan === $orang[5] && $tanggal >= $keluarSejak => 'tidak bekerja',
            $melingkar !== null => 'melingkar mulai '.CarbonImmutable::parse($melingkar)->translatedFormat('j F Y').',',
            default => 'diterima',
        };

        try {
            AlatUjiPenempatan::gantiAtasan($siapa, $atasan, $tanggal, ['confirmedThrough' => $sesudahnya->first()?->effective_from->subDay()]);
            $nyata = 'diterima';
        } catch (AssignmentRejected $galat) {
            $nyata = $galat->getMessage();
        }

        expect(str_contains($nyata, $harapan))->toBeTrue("benih {$benih}, penyimpanan {$i}: seharusnya {$harapan}, hasilnya {$nyata}");
        $hasil[explode(' mulai', $harapan)[0]]++;
    }

    expect(EmployeeAssignment::query()->count())->toBe(7 + $hasil['diterima'], "benih {$benih}")
        // Tanpa ini, data acak yang kebetulan berat sebelah terlihat lulus.
        ->and(array_sum($hasil))->toBe(200, "benih {$benih}")
        ->and(min($hasil['diterima'], $hasil['melingkar']))->toBeGreaterThan(20, "benih {$benih}")
        ->and($hasil['tidak bekerja'])->toBeGreaterThan(0, "benih {$benih}");
});
