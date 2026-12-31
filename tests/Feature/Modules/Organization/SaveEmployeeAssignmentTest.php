<?php

use App\Models\User;
use App\Modules\Organization\Actions\SaveEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRangeUnconfirmed;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

beforeEach(function () {
    $this->orang = Employee::factory()->create();
    $this->unit = AlatUjiPenempatan::unit();
    $this->lain = AlatUjiPenempatan::unit();
    $this->tulis = fn (string $tanggal, array $isi = []) => AlatUjiPenempatan::tulis($this->orang, $tanggal, $this->unit, $isi);
    $this->simpan = fn (string $tanggal, array $isi = []) => AlatUjiPenempatan::simpan($this->orang, $tanggal, [...$this->lain, ...$isi]);
    $this->jabatanPada = fn (string ...$tanggal): array => array_map(
        fn (string $hari): ?int => app(EmployeeAssignments::class)->on($this->orang->id, new DateTimeImmutable($hari))?->positionId, $tanggal);
    $this->rentang = fn (AssignmentSnapshot|AssignmentRangeUnconfirmed $isi): array => [
        $isi->effectiveFrom->format('Y-m-d H:i:s'), $isi->effectiveThrough?->format('Y-m-d H:i:s')];
});

it('membatasi perubahan mundur sampai perubahan berikutnya, seperti contoh dari HR', function () {
    ($this->tulis)('2026-01-01');
    $desember = AlatUjiPenempatan::unit();
    AlatUjiPenempatan::tulis($this->orang, '2026-12-01', $desember);
    // Perubahan yang lebih jauh tidak ikut menentukan rentangnya.
    ($this->tulis)('2027-03-01');
    $this->travelTo('2026-12-10 09:30:00');

    $hasil = ($this->simpan)('2026-11-01', ['confirmedThrough' => new DateTimeImmutable('2026-11-30')]);

    [$lama, $sisipan, $akhir] = [$this->unit['position']->id, $this->lain['position']->id, $desember['position']->id];
    expect(($this->rentang)($hasil))->toBe(['2026-11-01 00:00:00', '2026-11-30 00:00:00'])
        ->and(($this->jabatanPada)('2026-10-31', '2026-11-01', '2026-11-30', '2026-12-01', '2027-02-28'))->toBe([$lama, $sisipan, $sisipan, $akhir, $akhir]);
});

it('menyimpan perubahan masa depan sekarang, yang baru berlaku pada tanggalnya', function () {
    $semula = ($this->tulis)('2026-01-01');
    $this->travelTo('2026-05-10 09:30:00');
    $hasil = ($this->simpan)('2026-09-01');

    expect(($this->rentang)($hasil))->toBe(['2026-09-01 00:00:00', null])
        ->and(($this->jabatanPada)('2026-05-10', '2026-08-31', '2026-09-01'))->toBe([$semula->position_id, $semula->position_id, $this->lain['position']->id]);
});

it('meminta konfirmasi bila rentangnya berbeda dari yang dikonfirmasi, tanpa menyimpan apa pun', function (?string $berikutnya, ?string $dikonfirmasi, string $pesan) {
    ($this->tulis)('2026-01-01');
    $berikutnya === null || ($this->tulis)($berikutnya);
    $benar = $berikutnya === null ? null : new DateTimeImmutable("{$berikutnya} -1 day");
    $semula = AlatUjiPenempatan::riwayat($this->orang);

    expect(fn () => ($this->simpan)('2026-11-01', ['confirmedThrough' => $dikonfirmasi === null ? null : new DateTimeImmutable($dikonfirmasi)]))
        ->toThrow(function (AssignmentRangeUnconfirmed $galat) use ($benar, $pesan) {
            expect(($this->rentang)($galat))->toBe(['2026-11-01 00:00:00', $benar?->format('Y-m-d H:i:s')])
                ->and($galat->getMessage())->toBe($pesan);
        })
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe($semula)
        // Rentang dari penolakannya langsung diterima.
        ->and(($this->simpan)('2026-11-01', ['confirmedThrough' => $benar])->effectiveThrough?->format('Y-m-d'))->toBe($benar?->format('Y-m-d'));
})->with([
    ['2026-12-01', null, 'Perubahan ini berlaku mulai 1 November 2026 sampai 30 November 2026 saja, karena sesudah itu sudah ada perubahan lain. Konfirmasi tanggalnya, lalu simpan lagi.'],
    ['2026-12-01', '2026-12-01', 'Perubahan ini berlaku mulai 1 November 2026 sampai 30 November 2026 saja, karena sesudah itu sudah ada perubahan lain. Konfirmasi tanggalnya, lalu simpan lagi.'],
    ['2026-11-02', '2026-11-30', 'Perubahan ini berlaku mulai 1 November 2026 sampai 1 November 2026 saja, karena sesudah itu sudah ada perubahan lain. Konfirmasi tanggalnya, lalu simpan lagi.'],
    [null, '2026-11-30', 'Perubahan ini berlaku mulai 1 November 2026 dan seterusnya, karena tidak ada perubahan berikutnya. Konfirmasi tanggalnya, lalu simpan lagi.'],
]);

it('menolak data yang usang menurut baris yang berlaku pada tanggal mulainya', function () {
    [$lama, $berikutnya] = [($this->tulis)('2026-01-01'), ($this->tulis)('2026-12-01')];
    $batal = ($this->tulis)('2026-10-01', ['voided_at' => now()]);
    $isi = ['confirmedThrough' => new DateTimeImmutable('2026-11-30')];
    $pesan = 'Penempatan karyawan ini sudah berubah sejak halaman dibuka. Muat ulang halaman, lalu periksa lagi.';

    foreach ([null, $berikutnya->id, $batal->id] as $dilihat) {
        expect(fn () => ($this->simpan)('2026-11-01', [...$isi, 'seenAssignmentId' => $dilihat]))->toThrow(AssignmentRejected::class, $pesan);
    }

    expect(EmployeeAssignment::query()->count())->toBe(3)
        ->and(($this->simpan)('2026-11-01', [...$isi, 'seenAssignmentId' => $lama->id])->positionId)->toBe($this->lain['position']->id);
});

it('menerima penempatan pertama hanya bila pengguna melihat karyawannya belum punya penempatan', function () {
    $awal = ['status' => AssignmentStatus::Onboarding, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)];
    $orangLain = AlatUjiPenempatan::tulis(Employee::factory()->create(), '2026-01-01', $this->unit);

    expect(fn () => ($this->simpan)('2026-02-01', [...$awal, 'seenAssignmentId' => $orangLain->id]))->toThrow(AssignmentRejected::class, 'sudah berubah sejak halaman dibuka')
        ->and(($this->rentang)(($this->simpan)('2026-02-01', [...$awal, 'seenAssignmentId' => null])))->toBe(['2026-02-01 00:00:00', null])
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-02-01 onboarding']);
});

it('menolak tanggal sebelum penempatan pertama, apa pun baris yang dilihat pengguna', function () {
    $pertama = ($this->tulis)('2026-08-17');

    foreach ([null, $pertama->id] as $dilihat) {
        expect(fn () => ($this->simpan)('2026-08-16', ['seenAssignmentId' => $dilihat, 'confirmedThrough' => new DateTimeImmutable('2026-08-16')]))
            ->toThrow(AssignmentRejected::class, 'Tanggal ini sebelum penempatan pertama karyawan ini, yang mulai 17 Agustus 2026.');
    }

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-08-17 active']);
});

it('mengarahkan ke koreksi bila tanggalnya sudah punya perubahan, kecuali perubahan itu sudah dibatalkan', function () {
    ($this->tulis)('2026-01-01');
    ($this->tulis)('2026-03-01', ['voided_at' => now()]);
    ($this->simpan)('2026-03-01');

    expect(fn () => ($this->simpan)('2026-03-01', $this->unit))
        ->toThrow(AssignmentRejected::class, 'Penempatan karyawan ini sudah diubah pada tanggal yang sama. Koreksi perubahan yang sudah ada.')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active']);
});

it('tidak menyebut pelanggaran unik lain sebagai tanggal ganda', function () {
    $lama = ($this->tulis)('2026-01-01');
    EmployeeAssignment::creating(fn (EmployeeAssignment $baru) => $baru->forceFill(['id' => $lama->id]));

    expect(fn () => ($this->simpan)('2026-03-01'))->toThrow(UniqueConstraintViolationException::class, 'employee_assignments_pkey');
});

it('menolak unit yang nonaktif, lewat pemeriksaan di ActiveUnitTest', function () {
    ($this->tulis)('2026-01-01');
    $this->lain['department']->forceFill(['is_active' => false])->save();

    expect(fn () => ($this->simpan)('2026-02-01'))->toThrow(MasterDataRejected::class, 'Departemen ini nonaktif')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active']);
});

it('menolak alasan yang nonaktif atau sudah dihapus menurut database, dan menerimanya setelah diaktifkan', function () {
    ($this->tulis)('2026-01-01');
    [$alasan, $dihapus] = AssignmentReason::factory()->count(2)->create();
    AssignmentReason::query()->findOrFail($dihapus->id)->delete();
    $aktifkan = fn (bool $aktif) => AssignmentReason::query()->findOrFail($alasan->id)->forceFill(['is_active' => $aktif])->save();
    $aktifkan(false);

    foreach ([$dihapus, $alasan] as $satu) {
        expect(fn () => ($this->simpan)('2026-02-01', ['reason' => $satu]))->toThrow(AssignmentRejected::class, 'Alasan ini nonaktif atau sudah dihapus. Pilih alasan lain.');
    }

    $aktifkan(true);
    ($this->simpan)('2026-02-01', ['reason' => $alasan]);
    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('reason_id')->last())->toBe($alasan->id);
});

it('menolak perubahan yang tidak mengubah apa pun, dan menerima perubahan satu unit saja', function () {
    ($this->tulis)('2026-01-01');
    $badan = $this->unit['legalEntity'];
    $unitLain = AlatUjiPenempatan::unit($badan);

    expect(fn () => ($this->simpan)('2026-02-01', $this->unit))->toThrow(AssignmentRejected::class, 'Tidak ada yang berubah dari penempatan sebelumnya.');

    foreach (['branch' => '2026-02-01', 'department' => '2026-03-01', 'position' => '2026-04-01'] as $unit => $tanggal) {
        $this->unit[$unit] = $unitLain[$unit];
        ($this->simpan)($tanggal, $this->unit);
    }

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-02-01 active', '2026-03-01 active', '2026-04-01 active']);
});

it('menganggap jabatan sementara yang menjadi tetap sebagai perubahan', function () {
    ($this->tulis)('2026-01-01', ['reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::TemporaryAssignment)->id, 'original_position_id' => $this->lain['position']->id]);

    ($this->simpan)('2026-02-01', $this->unit);

    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('original_position_id')->all())->toBe([$this->lain['position']->id, null]);
});

it('menolak tanggal sebelum golongan pertama jabatannya, juga untuk penempatan pertama', function () {
    ($this->tulis)('2026-01-01');
    $jabatan = AlatUjiPenempatan::jabatan($this->lain['legalEntity'], sejak: '2026-06-01');
    $awal = ['status' => AssignmentStatus::Onboarding, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)];
    $pesan = 'Jabatan ini belum punya golongan pada tanggal ini.';

    expect(fn () => ($this->simpan)('2026-05-31', ['position' => $jabatan]))->toThrow(AssignmentRejected::class, $pesan)
        ->and(fn () => AlatUjiPenempatan::simpan(Employee::factory()->create(), '2026-05-31', [...$this->lain, ...$awal, 'position' => $jabatan]))->toThrow(AssignmentRejected::class, $pesan)
        ->and(EmployeeAssignment::query()->count())->toBe(1)
        ->and(($this->simpan)('2026-06-01', ['position' => $jabatan])->positionId)->toBe($jabatan->id);
});

it('menyalin atasan dari baris yang digantikan, bukan dari baris terbaru', function () {
    [$atasan, $atasanBaru] = Employee::factory()->count(2)->create();
    ($this->tulis)('2026-01-01', ['manager_id' => $atasan->id]);
    ($this->tulis)('2026-12-01', ['manager_id' => $atasanBaru->id]);
    ($this->simpan)('2026-11-01', ['confirmedThrough' => new DateTimeImmutable('2026-11-30')]);

    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('manager_id')->all())->toBe([$atasan->id, $atasan->id, $atasanBaru->id]);
});

it('mencatat pencatat dan waktunya, serta nilainya di riwayat perubahan', function () {
    ($this->tulis)('2026-01-01');
    [$pencatat, $alasan] = [User::factory()->create(), AlatUjiPenempatan::alasan(AssignmentReasonCode::Reorganization)];
    $this->travelTo('2026-12-10 09:30:00');
    $this->actingAs(User::factory()->create());

    $baris = EmployeeAssignment::query()->findOrFail(($this->simpan)('2026-11-01', ['recorder' => $pencatat, 'reason' => $alasan])->assignmentId);

    expect([$baris->recorder_id, $baris->created_at->format('Y-m-d H:i:s')])->toBe([$pencatat->id, '2026-12-10 09:30:00'])
        ->and(AlatUjiOrganisasi::riwayat($baris))->toEqual([['created', [], [
            'employee_id' => $this->orang->id, 'effective_from' => '2026-11-01', 'status' => 'active',
            'legal_entity_id' => $this->lain['legalEntity']->id, 'branch_id' => $this->lain['branch']->id,
            'department_id' => $this->lain['department']->id, 'position_id' => $this->lain['position']->id,
            'manager_id' => null, 'reason_id' => $alasan->id, 'recorder_id' => $pencatat->id, 'corrects_id' => null,
        ]]]);
});

it('tidak meninggalkan baris bila gagal di tengah', function () {
    ($this->tulis)('2026-01-01');
    $audit = DB::table('audits')->where('auditable_type', EmployeeAssignment::class);
    $semula = $audit->count();
    // Sesudah barisnya tersimpan dan sebelum transaksinya selesai.
    EmployeeAssignment::saved(function () use ($audit, $semula) {
        expect([EmployeeAssignment::query()->count(), $audit->count()])->toBe([2, $semula + 1]);
        throw new RuntimeException('gagal di tengah');
    });

    expect(fn () => ($this->simpan)('2026-02-01'))->toThrow(RuntimeException::class, 'gagal di tengah')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active'])
        ->and($audit->count())->toBe($semula);
});

it('mengunci tabelnya sebelum membaca apa pun, tanpa menahan pembaca', function () {
    ($this->tulis)('2026-01-01');
    $isian = AlatUjiPenempatan::isian($this->orang, '2026-02-01', $this->lain);
    $kunci = [];
    EmployeeAssignment::creating(function () use (&$kunci) {
        $kunci = DB::table('pg_locks')->whereRaw("relation = 'employee_assignments'::regclass and pid = pg_backend_pid()")->pluck('mode')->all();
    });
    DB::enableQueryLog();
    app(SaveEmployeeAssignment::class)->handle(...$isian);

    expect(DB::getQueryLog()[0]['query'])->toBe('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE')
        ->and($kunci)->toContain('ShareRowExclusiveLock')->not->toContain('AccessExclusiveLock');
});

it('memakai tanggal yang tertulis di objek, dan menolak tanggal yang membawa jam', function () {
    ($this->tulis)('2026-01-01');
    ($this->tulis)('2026-04-01');
    $wib = new DateTimeZone('Asia/Jakarta');
    $isi = ['effectiveFrom' => new DateTimeImmutable('2026-02-01', $wib), 'confirmedThrough' => new DateTimeImmutable('2026-03-31', $wib)];

    foreach (array_keys($isi) as $kolom) {
        expect(fn () => ($this->simpan)('2026-02-01', [...$isi, $kolom => $isi[$kolom]->setTimezone(new DateTimeZone('UTC'))]))
            ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam');
    }

    expect(($this->rentang)(($this->simpan)('2026-02-01', $isi)))->toBe(['2026-02-01 00:00:00', '2026-03-31 00:00:00']);
});
