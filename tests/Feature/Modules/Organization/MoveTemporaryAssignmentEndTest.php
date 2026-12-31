<?php

use App\Models\User;
use App\Modules\Organization\Actions\ExitEmployee;
use App\Modules\Organization\Actions\MoveTemporaryAssignmentEnd;
use App\Modules\Organization\Actions\RejoinEmployee;
use App\Modules\Organization\Actions\SaveTemporaryAssignment;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Memindahkan tanggal selesai penugasan sementara, dan keluar di tengahnya. Orangnya aktif sejak 1 Januari 2026, lalu
 * bertugas sementara dari 1 sampai 31 Maret, sehingga baris kembalinya 1 April.
 */

beforeEach(function () {
    [$this->unit, $this->tugas] = [AlatUjiPenempatan::unit(), AlatUjiPenempatan::unit()];
    [$this->atasan, $this->orang] = [Employee::factory()->create(), Employee::factory()->create()];
    AlatUjiPenempatan::tulis($this->atasan, '2026-01-01', $this->unit);
    AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['manager_id' => $this->atasan->id]);
    $this->tugaskan = fn (string $mulai = '2026-03-01', string $selesai = '2026-03-31', array $isi = []) => app(SaveTemporaryAssignment::class)->handle(...[
        'employee' => $this->orang, 'effectiveFrom' => new DateTimeImmutable($mulai), 'lastDay' => new DateTimeImmutable($selesai), ...$this->tugas, 'recorder' => User::factory()->createQuietly(),
        'seenAssignmentId' => AlatUjiPenempatan::berlaku($this->orang)->where('effective_from', '<=', $mulai)->get()->last()?->id, ...$isi]);
    $this->baris = fn (string $tanggal): EmployeeAssignment => AlatUjiPenempatan::berlaku($this->orang)->where('effective_from', $tanggal)->sole();
    $this->pindahkan = fn (string $selesai, ?EmployeeAssignment $kembali = null) => app(MoveTemporaryAssignmentEnd::class)->handle(
        $kembali ?? AlatUjiPenempatan::berlaku($this->orang)->where('reason_id', AlatUjiPenempatan::alasan(AssignmentReasonCode::TemporaryAssignmentEnd)->id)->get()->last(),
        new DateTimeImmutable($selesai), $this->pencatat ??= User::factory()->createQuietly());
    $this->keluar = fn (string $hariTerakhir) => app(ExitEmployee::class)->handle($this->orang, new DateTimeImmutable($hariTerakhir), User::factory()->createQuietly());
    $this->batalkan = fn (string $tanggal) => app(VoidEmployeeAssignment::class)->handle(($this->baris)($tanggal));
    // Jabatan pada setiap tanggal: semula, tugas, atau null bila tidak bekerja.
    $this->jabatan = fn (string ...$tanggal): array => array_map(fn (string $hari): ?string => match (app(EmployeeAssignments::class)->on($this->orang->id, new DateTimeImmutable($hari))?->positionId) {
        null => null, $this->unit['position']->id => 'semula', $this->tugas['position']->id => 'tugas',
    }, $tanggal);
    $this->ditolak = function (Closure $perintah, string $pesan, string $galat = AssignmentRejected::class) {
        $isi = fn (): array => [DB::table('employee_assignments')->orderBy('id')->get()->toArray(), DB::table('audits')->count()];
        $semula = $isi();
        expect($perintah)->toThrow($galat, $pesan)->and($isi())->toEqual($semula);
    };
});

it('memindahkan baris kembali tanpa meninggalkan dua baris', function (string $selesai, string $kembali) {
    ($this->tugaskan)();
    $lama = ($this->baris)('2026-04-01');
    ($this->pindahkan)($selesai);
    $baru = ($this->baris)($kembali);
    $isi = fn (EmployeeAssignment $baris): array => array_diff_key($baris->getAttributes(), array_flip(['id', 'effective_from', 'recorder_id', 'created_at', 'voided_at']));

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active', "{$kembali} active"])
        ->and(($this->jabatan)('2026-02-28', '2026-03-01', $selesai, $kembali))->toBe(['semula', 'tugas', 'tugas', 'semula'])
        ->and($isi($baru))->toEqual($isi($lama))
        ->and($baru->recorder_id)->toBe($this->pencatat->id)
        // Bukan koreksi data. Rencana lamanya tetap terlihat sebagai jejak.
        ->and($baru->corrects_id)->toBeNull()
        ->and($lama->fresh()->voided_at)->not->toBeNull();

    ($this->pindahkan)('2026-04-20');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active', '2026-04-21 active']);
})->with(['diperpanjang' => ['2026-06-30', '2026-07-01'], 'dipercepat' => ['2026-03-10', '2026-03-11'], 'tinggal sehari' => ['2026-03-01', '2026-03-02']]);

it('menolak pemindahan yang tidak sah, dan tanggal selesai semula tetap berlaku', function (string $selesai, string $pesan, ?Closure $siapkan = null) {
    ($this->tugaskan)();
    $kembali = $siapkan?->call($this) ?? ($this->baris)('2026-04-01');

    ($this->ditolak)(fn () => ($this->pindahkan)($selesai, $kembali), $pesan);
})->with([
    'sebelum mulai' => ['2026-02-28', 'Tanggal selesai penugasan tidak boleh sebelum tanggal mulainya.'],
    'tanggalnya sama' => ['2026-03-31', 'Tanggal selesainya sama dengan yang sudah tercatat.'],
    'bukan baris kembali' => ['2026-04-30', 'Ini bukan akhir sebuah penugasan sementara', fn () => ($this->baris)('2026-03-01')],
    'melewati perubahan lain' => ['2026-04-30', 'Sudah ada perubahan lain mulai 1 Mei 2026', fn () => tap(null, fn () => AlatUjiPenempatan::simpan($this->orang, '2026-05-01', $this->tugas))],
    'sudah dipindahkan orang lain' => ['2026-04-30', 'sudah dikoreksi atau dibatalkan orang lain', fn () => tap(($this->baris)('2026-04-01'), fn () => ($this->pindahkan)('2026-03-15'))],
    'sudah batal karena keluar' => ['2026-04-30', 'sudah dikoreksi atau dibatalkan orang lain', fn () => tap(($this->baris)('2026-04-01'), fn () => ($this->keluar)('2026-03-15'))],
]);

it('menolak perpanjangan yang membentuk lingkaran atasan', function () {
    AlatUjiPenempatan::gantiAtasan($this->orang, ManagerOption::None, '2026-02-01');
    AlatUjiPenempatan::gantiAtasan($this->atasan, $this->orang, '2026-04-01');
    ($this->tugaskan)(isi: ['manager' => $this->atasan]);

    ($this->ditolak)(fn () => ($this->pindahkan)('2026-04-01'), 'Rantai atasan karyawan ini melingkar mulai 1 April 2026');
});

it('memeriksa unit penugasan saat diperpanjang, tetapi tidak menahan karyawan yang kembali lebih cepat', function () {
    ($this->tugaskan)();
    $this->tugas['branch']->forceFill(['is_active' => false])->save();
    $this->unit['branch']->forceFill(['is_active' => false])->save();

    ($this->ditolak)(fn () => ($this->pindahkan)('2026-04-30'), 'Cabang ini nonaktif', MasterDataRejected::class);
    ($this->pindahkan)('2026-03-15');
    expect(($this->jabatan)('2026-03-15', '2026-03-16'))->toBe(['tugas', 'semula']);
});

it('mengirim satu event sejak hari pertama yang bisa berbeda', function (string $selesai, string $harapan) {
    ($this->tugaskan)();
    $terkirim = [];
    Event::listen(function (AssignmentChanged $event) use (&$terkirim) {
        $terkirim[] = [$event->employeeId, $event->effectiveFrom->format('Y-m-d H:i')];
    });

    ($this->pindahkan)($selesai);
    expect($terkirim)->toBe([[$this->orang->id, $harapan]]);
})->with([['2026-04-30', '2026-04-01 00:00'], ['2026-03-10', '2026-03-11 00:00']]);

it('mencatat keluar di tengah penugasan, dan karyawannya tidak aktif lagi sesudahnya', function (string $hariTerakhir, string $besoknya) {
    ($this->tugaskan)();
    ($this->keluar)($hariTerakhir);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active', "{$besoknya} exited"])
        ->and(($this->jabatan)($hariTerakhir, $besoknya, '2026-04-01', '2026-04-02', '2099-12-31'))->toBe(['tugas', null, null, null, null]);
    ($this->ditolak)(fn () => AlatUjiPenempatan::simpan($this->orang, '2026-03-01', $this->unit), 'Karyawan ini bertugas sementara mulai 1 Maret 2026');
})->with(['hari pertama' => ['2026-03-01', '2026-03-02'], 'di tengah' => ['2026-03-15', '2026-03-16'], 'hari terakhir' => ['2026-03-31', '2026-04-01']]);

it('tidak membatalkan apa pun bila keluarnya ditolak atau sesudah penugasan selesai', function () {
    ($this->tugaskan)();
    ($this->ditolak)(fn () => ($this->keluar)('2026-02-28'), 'Sudah ada perubahan lain mulai 1 Maret 2026.');

    AlatUjiPenempatan::simpan($this->orang, '2026-05-01', $this->tugas);
    ($this->ditolak)(fn () => ($this->keluar)('2026-03-15'), 'Sudah ada perubahan lain mulai 1 Mei 2026.');

    ($this->batalkan)('2026-05-01');
    ($this->keluar)('2026-04-01');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active', '2026-04-01 active', '2026-04-02 exited']);
});

it('melanjutkan penugasan sampai tanggal selesai semula bila keluarnya dibatalkan', function () {
    $this->travelTo('2026-03-01 08:00:00');
    ($this->tugaskan)();
    ($this->pindahkan)('2026-04-30');
    // Penugasan lain yang dibatalkan lebih dulu, dan penugasan di masa kerja berikutnya, tidak boleh tertukar.
    ($this->tugaskan)('2026-07-01', '2026-07-31');
    $this->travel(1)->minutes();
    ($this->batalkan)('2026-07-01');
    $this->travel(1)->minutes();
    ($this->keluar)('2026-03-15');
    $this->travel(1)->minutes();
    app(RejoinEmployee::class)->handle($this->orang, new DateTimeImmutable('2026-08-01'), ...$this->unit, recorder: $this->pencatat, manager: ManagerOption::None);
    AlatUjiPenempatan::simpan($this->orang, '2026-08-10', [...$this->unit, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)]);
    ($this->tugaskan)('2026-09-01', '2026-09-30');
    $this->travel(1)->minutes();
    array_map($this->batalkan, ['2026-09-01', '2026-08-10', '2026-08-01', '2026-03-16']);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-01 active', '2026-05-01 active'])
        ->and(($this->jabatan)('2026-03-16', '2026-04-30', '2026-05-01'))->toBe(['tugas', 'tugas', 'semula'])
        ->and(($this->baris)('2026-05-01')->recorder_id)->toBe($this->pencatat->id);

    // Tanggal keluar yang salah diganti: dibatalkan, lalu dicatat ulang.
    ($this->keluar)('2026-04-10');
    expect(($this->jabatan)('2026-04-10', '2026-04-11', '2026-05-01'))->toBe(['tugas', null, null]);

    // Dipindahkan dan keluar pada detik yang sama: yang dipulihkan tanggal selesai yang terakhir.
    ($this->batalkan)('2026-04-11');
    ($this->pindahkan)('2026-04-20');
    ($this->keluar)('2026-04-10');
    ($this->batalkan)('2026-04-11');
    expect(($this->jabatan)('2026-04-20', '2026-04-21'))->toBe(['tugas', 'semula']);
});

it('membatalkan penugasan orang yang sudah keluar tanpa mengaktifkannya lagi', function () {
    ($this->tugaskan)();
    ($this->keluar)('2026-03-15');
    ($this->batalkan)('2026-03-01');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-16 exited']);

    ($this->batalkan)('2026-03-16');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active']);
});

it('hanya menerima satu dari dua orang yang memindahkan tanggal selesai bersamaan', function () {
    DB::rollBack();
    $kembali = DB::transaction(function (): int {
        [$unit, $tugas, $orang] = [AlatUjiPenempatan::unit(), AlatUjiPenempatan::unit(), Employee::factory()->create()];
        $semula = AlatUjiPenempatan::tulis($orang, '2026-01-01', $unit);
        app(SaveTemporaryAssignment::class)->handle($orang, new DateTimeImmutable('2026-03-01'), new DateTimeImmutable('2026-03-31'), ...$tugas, recorder: User::factory()->create(), seenAssignmentId: $semula->id);

        return AlatUjiPenempatan::berlaku($orang)->get()->last()->id;
    });
    $pindahkan = fn (string $selesai): string => "app(App\Modules\Organization\Actions\MoveTemporaryAssignmentEnd::class)->handle(App\Modules\Organization\Models\EmployeeAssignment::findOrFail({$kembali}),
        new DateTimeImmutable('{$selesai}'), App\Models\User::query()->firstOrFail());";

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($pindahkan('2026-04-30')), $pindahkan('2026-03-15')))->toStartWith('AssignmentRejected 0 Penempatan ini sudah dikoreksi')
        ->and(AlatUjiPenempatan::riwayat(Employee::query()->sole()))->toBe(['2026-01-01 active', '2026-03-01 active', '2026-05-01 active']);
});
