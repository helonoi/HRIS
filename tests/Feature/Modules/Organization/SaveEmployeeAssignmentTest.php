<?php

use App\Models\User;
use App\Modules\Organization\Actions\SaveEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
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
    $this->rentang = fn (AssignmentSnapshot $isi): array => [
        $isi->effectiveFrom->format('Y-m-d H:i:s'), $isi->effectiveThrough?->format('Y-m-d H:i:s')];
});

it('membatasi perubahan mundur sampai perubahan berikutnya, seperti contoh dari HR', function () {
    ($this->tulis)('2026-01-01');
    $desember = AlatUjiPenempatan::unit();
    AlatUjiPenempatan::tulis($this->orang, '2026-12-01', $desember);
    // Perubahan yang lebih jauh tidak ikut menentukan rentangnya.
    ($this->tulis)('2027-03-01');
    $this->travelTo('2026-12-10 09:30:00');

    $hasil = ($this->simpan)('2026-11-01');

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

it('menolak data yang usang menurut baris yang berlaku pada tanggal mulainya', function () {
    [$lama, $berikutnya] = [($this->tulis)('2026-01-01'), ($this->tulis)('2026-12-01')];
    $batal = ($this->tulis)('2026-10-01', ['voided_at' => now()]);
    $pesan = 'Penempatan karyawan ini sudah berubah sejak halaman dibuka. Muat ulang halaman, lalu periksa lagi.';

    foreach ([null, $berikutnya->id, $batal->id] as $dilihat) {
        expect(fn () => ($this->simpan)('2026-11-01', ['seenAssignmentId' => $dilihat]))->toThrow(AssignmentRejected::class, $pesan);
    }

    expect(EmployeeAssignment::query()->count())->toBe(3)
        ->and(($this->simpan)('2026-11-01', ['seenAssignmentId' => $lama->id])->positionId)->toBe($this->lain['position']->id);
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
        expect(fn () => ($this->simpan)('2026-08-16', ['seenAssignmentId' => $dilihat]))
            ->toThrow(AssignmentRejected::class, 'Tanggal ini sebelum penempatan pertama karyawan ini, yang mulai 17 Agustus 2026.');
    }

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-08-17 active']);
});

it('menolak unit yang nonaktif, lewat pemeriksaan di ActiveUnitTest', function () {
    ($this->tulis)('2026-01-01');
    $this->lain['department']->forceFill(['is_active' => false])->save();

    expect(fn () => ($this->simpan)('2026-02-01'))->toThrow(MasterDataRejected::class, 'Departemen ini nonaktif')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active']);
});

it('menyalin atasan dari baris yang digantikan, bukan dari baris terbaru', function () {
    [$atasan, $atasanBaru] = Employee::factory()->count(2)->create();
    ($this->tulis)('2026-01-01', ['manager_id' => $atasan->id]);
    ($this->tulis)('2026-12-01', ['manager_id' => $atasanBaru->id]);
    ($this->simpan)('2026-11-01');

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
            'manager_id' => null, 'reason_id' => $alasan->id, 'recorder_id' => $pencatat->id,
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
    $wib = new DateTimeImmutable('2026-02-01', new DateTimeZone('Asia/Jakarta'));

    expect(fn () => ($this->simpan)('2026-02-01', ['effectiveFrom' => $wib->setTimezone(new DateTimeZone('UTC'))]))
        ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam')
        ->and(($this->rentang)(($this->simpan)('2026-02-01', ['effectiveFrom' => $wib])))->toBe(['2026-02-01 00:00:00', null]);
});
