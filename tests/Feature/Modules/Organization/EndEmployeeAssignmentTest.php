<?php

use App\Models\User;
use App\Modules\Organization\Actions\CancelEmployeeJoining;
use App\Modules\Organization\Actions\ExitEmployee;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Keluar dan batal bergabung. Kecuali ditulis lain, orangnya onboarding sejak 1 Januari dan aktif sejak 1 Februari 2026.
 */

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    $this->orang = Employee::factory()->create();
    $this->pencatat = User::factory()->createQuietly();
    $this->onboarding = fn (string $tanggal = '2026-01-01') => AlatUjiPenempatan::tulis($this->orang, $tanggal, $this->unit, ['status' => AssignmentStatus::Onboarding]);
    $this->aktif = fn (string $tanggal = '2026-02-01') => AlatUjiPenempatan::tulis($this->orang, $tanggal, $this->unit);
    $this->keluar = fn (string $hariTerakhir) => app(ExitEmployee::class)->handle($this->orang, new DateTimeImmutable($hariTerakhir), $this->pencatat);
    $this->mundur = fn (string $sejak) => app(CancelEmployeeJoining::class)->handle($this->orang, new DateTimeImmutable($sejak), $this->pencatat);
    $this->batalkan = fn () => app(VoidEmployeeAssignment::class)->handle(AlatUjiPenempatan::berlaku($this->orang)->get()->last());
    $this->bekerja = fn (string ...$tanggal): array => array_map(
        fn (string $hari): bool => app(EmployeeAssignments::class)->on($this->orang->id, new DateTimeImmutable($hari)) !== null, $tanggal);
    $this->ditolak = function (Closure $perintah, string $pesan) {
        $isi = fn (): array => [DB::table('employee_assignments')->orderBy('id')->get()->toArray(), DB::table('audits')->count()];
        $semula = $isi();
        expect($perintah)->toThrow(AssignmentRejected::class, $pesan)->and($isi())->toEqual($semula);
    };
});

it('masih menghitung hari terakhir kerja sebagai bekerja, dan hari berikutnya tidak', function (string $hariTerakhir, string $besoknya) {
    ($this->onboarding)();
    ($this->aktif)();
    $isi = fn (): array => [DB::table('employees')->get()->toArray(), DB::table('employee_assignments')->orderBy('id')->limit(2)->get()->toArray()];
    $semula = $isi();
    // Dicatat sesudah maupun sebelum harinya tiba.
    $this->travelTo('2027-06-10 09:30:00');
    ($this->keluar)($hariTerakhir);
    $keluar = EmployeeAssignment::query()->latest('id')->firstOrFail();

    expect(($this->bekerja)($hariTerakhir, $besoknya, '2099-12-31'))->toBe([true, false, false])
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-01 active', "{$besoknya} exited"])
        ->and($keluar->recorder_id)->toBe($this->pencatat->id)
        ->and(AlatUjiOrganisasi::riwayat($keluar)[0][0])->toBe('created')
        // Tidak ada data yang dihapus atau dibatalkan.
        ->and($isi())->toEqual($semula);
})->with([['2026-02-01', '2026-02-02'], ['2026-12-31', '2027-01-01'], ['2028-02-28', '2028-02-29']]);

it('mencatat atasan yang keluar walau bawahannya belum punya pengganti', function () {
    ($this->aktif)('2026-01-01');
    $bawahan = Employee::factory()->create();
    $baris = AlatUjiPenempatan::tulis($bawahan, '2026-01-01', $this->unit, ['manager_id' => $this->orang->id]);
    ($this->keluar)('2026-03-31');
    $atasan = fn (string $hari): ?int => app(EmployeeAssignments::class)->on($bawahan->id, new DateTimeImmutable($hari))?->managerId;

    expect([$atasan('2026-03-31'), $atasan('2026-04-01')])->toBe([$this->orang->id, null])
        // Masih terlihat siapa yang perlu digantikan.
        ->and($baris->fresh()->manager_id)->toBe($this->orang->id);
});

it('menolak perubahan penempatan sesudah tanggal keluar, tetapi bukan sebelumnya', function () {
    ($this->aktif)('2026-01-01');
    ($this->keluar)('2026-03-31');
    $lain = AlatUjiPenempatan::unit();
    $ubah = fn (string $tanggal, ?string $sampai = null) => AlatUjiPenempatan::simpan($this->orang, $tanggal,
        [...$lain, 'confirmedThrough' => $sampai === null ? null : new DateTimeImmutable($sampai)]);

    foreach (['2026-04-01', '2026-04-02', '2030-01-01'] as $tanggal) {
        ($this->ditolak)(fn () => $ubah($tanggal), 'Karyawan ini sudah keluar atau batal bergabung pada tanggal ini.');
    }

    $ubah('2026-03-31', '2026-03-31');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-03-31 active', '2026-04-01 exited']);
});

it('menolak keluar yang tidak sah tanpa mengubah apa pun', function (array $riwayat, string $hariTerakhir, string $pesan) {
    foreach ($riwayat as $status => $tanggal) {
        ($this->{$status})($tanggal);
    }

    ($this->ditolak)(fn () => ($this->keluar)($hariTerakhir), $pesan);
})->with([
    'belum punya penempatan' => [[], '2026-03-31', 'Karyawan ini belum punya penempatan.'],
    'belum mulai' => [['onboarding' => '2026-01-01'], '2025-12-31', 'Karyawan ini belum mulai bekerja pada tanggal ini. Bila ia mundur, catat sebagai batal bergabung.'],
    'ada perubahan besoknya' => [['onboarding' => '2026-01-01', 'aktif' => '2026-02-01'], '2026-01-31', 'Sudah ada perubahan lain mulai 1 Februari 2026. Batalkan perubahan itu lebih dulu, lalu catat lagi.'],
    'sudah keluar' => [['aktif' => '2026-01-01', 'keluar' => '2026-03-31'], '2026-04-01', 'Karyawan ini sudah tidak bekerja sejak 1 April 2026.'],
    'sudah ada tanggal keluar lain' => [['aktif' => '2026-01-01', 'keluar' => '2026-03-31'], '2026-02-28', 'Sudah ada perubahan lain mulai 1 April 2026.'],
    'batal bergabung' => [['onboarding' => '2026-01-01', 'mundur' => '2026-01-15'], '2026-01-31', 'Karyawan ini sudah tidak bekerja sejak 15 Januari 2026.'],
]);

it('mengganti tanggal keluar dengan membatalkannya lalu mencatat ulang', function () {
    ($this->aktif)('2026-01-01');
    ($this->keluar)('2026-03-31');
    ($this->batalkan)();
    ($this->keluar)('2026-04-30');

    expect(($this->bekerja)('2026-04-01', '2026-04-30', '2026-05-01'))->toBe([true, true, false]);
});

it('menerima keluar selama onboarding, dan batal bergabung hanya selama onboarding', function () {
    ($this->onboarding)();
    ($this->keluar)('2026-01-20');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-01-21 exited']);
    ($this->batalkan)();

    ($this->mundur)('2026-01-15');
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-01-15 did_not_join'])
        ->and(($this->bekerja)('2026-01-14', '2026-01-15'))->toBe([true, false]);
    ($this->batalkan)();

    ($this->aktif)();
    ($this->ditolak)(fn () => ($this->mundur)('2026-02-02'), 'Batal bergabung hanya untuk yang masih onboarding. Karyawan ini sudah aktif, jadi catat sebagai keluar.');
    // Rencana aktifnya dibatalkan lebih dulu, supaya tidak berlaku lagi sesudahnya.
    ($this->ditolak)(fn () => ($this->mundur)('2026-01-15'), 'Sudah ada perubahan lain mulai 1 Februari 2026.');
});

it('tidak pernah menghitung orang yang mundur sebelum onboarding mulai sebagai bekerja', function (string $mundur) {
    $rencana = ($this->onboarding)('2026-01-05');
    ($this->mundur)($mundur);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(["{$mundur} did_not_join"])
        ->and(($this->bekerja)('2026-01-04', '2026-01-05', '2026-01-06'))->toBe([false, false, false])
        // Rencananya tetap tersimpan sebagai jejak.
        ->and($rencana->fresh()->voided_at)->not->toBeNull();
    ($this->ditolak)(fn () => ($this->mundur)('2025-12-01'), 'Sudah ada perubahan lain mulai');

    // Salah catat: dibatalkan, lalu penempatan pertamanya dicatat ulang di tanggal yang sama.
    ($this->batalkan)();
    AlatUjiPenempatan::simpan($this->orang, '2026-01-05', [...$this->unit, 'status' => AssignmentStatus::Onboarding, 'reason' => AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)]);
    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-05 onboarding']);
})->with(['2025-12-28', '2026-01-05']);

it('tidak membatalkan sendiri rencana onboarding yang bukan satu-satunya', function () {
    ($this->onboarding)('2026-01-05');
    ($this->onboarding)('2026-01-10');

    ($this->ditolak)(fn () => ($this->mundur)('2026-01-08'), 'Sudah ada perubahan lain mulai 10 Januari 2026.');
});

it('menolak tanggal yang membawa jam', function () {
    ($this->onboarding)();

    expect(fn () => ($this->keluar)('2026-01-20 17:00:00'))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam')
        ->and(fn () => ($this->mundur)('2026-01-20 17:00:00'))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam');
});

it('mengirim satu event sejak hari pertama yang tidak bekerja, dan tidak mengirimnya bila ditolak', function () {
    $terkirim = [];
    Event::listen(function (AssignmentChanged $event) use (&$terkirim) {
        $terkirim[] = [$event->employeeId, $event->effectiveFrom->format('Y-m-d H:i')];
    });
    ($this->aktif)('2026-01-01');
    ($this->ditolak)(fn () => ($this->mundur)('2026-03-31'), 'Batal bergabung hanya');
    expect($terkirim)->toBe([]);

    ($this->keluar)('2026-03-31');
    expect($terkirim)->toBe([[$this->orang->id, '2026-04-01 00:00']]);
});

it('menolak tanggal keluar bila orang lain lebih dulu menyimpan perubahan sesudahnya', function () {
    DB::rollBack();
    [$baris, $lain] = DB::transaction(function (): array {
        $lain = AlatUjiPenempatan::unit();

        return [AlatUjiPenempatan::tulis(Employee::factory()->create(), '2026-01-01', AlatUjiPenempatan::unit()), $lain];
    });
    $orang = $baris->employee;
    $keluar = "app(App\Modules\Organization\Actions\ExitEmployee::class)->handle(App\Modules\Organization\Models\Employee::findOrFail({$orang->id}), new DateTimeImmutable('2026-03-31'), App\Models\User::query()->firstOrFail());";

    expect(AlatUjiOrganisasi::bersamaan(fn () => AlatUjiPenempatan::simpan($orang, '2026-05-01', $lain), $keluar))->toStartWith('AssignmentRejected 0 Sudah ada perubahan lain mulai 1 Mei 2026.')
        ->and(AlatUjiPenempatan::riwayat($orang))->toBe(['2026-01-01 active', '2026-05-01 active']);
});
