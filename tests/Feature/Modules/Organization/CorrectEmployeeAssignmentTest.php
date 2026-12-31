<?php

use App\Modules\Organization\Actions\SwitchAssignmentReason;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRangeUnconfirmed;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Koreksi penempatan. Pembatalan tanpa pengganti diuji di VoidEmployeeAssignmentTest. Riwayat contohnya: onboarding 1 Januari, aktif 1 Februari, lalu pindah unit 1 Maret
 * 2026. Pemeriksaan yang sama dengan penyimpanan biasa diuji di SaveEmployeeAssignment*Test.
 */

beforeEach(function () {
    $this->badan = LegalEntity::factory()->create();
    [$this->unit, $this->unitBaru, $this->unitLain] = [AlatUjiPenempatan::unit($this->badan, 10), AlatUjiPenempatan::unit($this->badan, 20), AlatUjiPenempatan::unit($this->badan, 30)];
    $this->orang = Employee::factory()->create();
    $promosi = ['reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Promotion)->id];
    $this->awal = AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);
    $this->aktif = AlatUjiPenempatan::tulis($this->orang, '2026-02-01', $this->unit);
    $this->pindah = AlatUjiPenempatan::tulis($this->orang, '2026-03-01', $this->unitBaru, $promosi);
    $this->isi = fn (): array => [DB::table('employee_assignments')->orderBy('id')->get()->toArray(), DB::table('audits')->count()];
    $this->ditolak = function (Closure $perintah, string $pesan, string $galat = AssignmentRejected::class) {
        $semula = ($this->isi)();
        expect($perintah)->toThrow($galat, $pesan)->and(($this->isi)())->toEqual($semula);
    };
});

it('mengganti baris yang salah tanpa menghapus jejaknya, dan membawa alasan aslinya', function () {
    $semula = $this->pindah->fresh()->getAttributes();
    $hasil = AlatUjiPenempatan::koreksi($this->pindah, $this->unitLain);
    $pengganti = EmployeeAssignment::query()->findOrFail($hasil->assignmentId);

    expect(AlatUjiPenempatan::berlaku($this->orang)->pluck('id')->all())->toBe([$this->awal->id, $this->aktif->id, $pengganti->id])
        ->and($hasil->positionId)->toBe($this->unitLain['position']->id)
        ->and($pengganti->reason_id)->toBe($this->pindah->reason_id)
        // Tandanya hanya ada di pengganti, dan menunjuk isi sebelum koreksi yang masih utuh.
        ->and(EmployeeAssignment::query()->whereNotNull('corrects_id')->pluck('id')->all())->toBe([$pengganti->id])
        ->and(array_diff_key($pengganti->corrects->getAttributes(), ['voided_at' => 1]))->toBe(array_diff_key($semula, ['voided_at' => 1]))
        ->and($pengganti->corrects->voided_at)->not->toBeNull()
        ->and(AlatUjiOrganisasi::riwayat($pengganti)[0][2]['corrects_id'])->toBe($this->pindah->id);

    // Koreksi atas koreksi.
    $kedua = AlatUjiPenempatan::koreksi($pengganti, $this->unitBaru)->assignmentId;
    expect(EmployeeAssignment::query()->findOrFail($kedua)->corrects->corrects->id)->toBe($this->pindah->id);
});

it('mengoreksi penempatan pertama, termasuk memajukan dan memundurkan tanggalnya', function (string $tanggal) {
    AlatUjiPenempatan::koreksi($this->awal, ['position' => AlatUjiPenempatan::jabatan($this->badan, 30, '2025-12-01'), 'confirmedThrough' => new DateTimeImmutable('2026-01-31')], $tanggal);

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(["{$tanggal} onboarding", '2026-02-01 active', '2026-03-01 active']);
})->with(['2025-12-15', '2026-01-01', '2026-01-10']);

it('mengoreksi perubahan dari onboarding ke aktif walau sesudahnya sudah ada perubahan lain', function () {
    AlatUjiPenempatan::koreksi($this->aktif, ['confirmedThrough' => new DateTimeImmutable('2026-02-28')], '2026-02-10');

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-10 active', '2026-03-01 active']);
});

it('menolak koreksi yang tidak sah, dan baris lamanya tetap berlaku', function (Closure $isi, ?string $tanggal, string $pesan, string $galat = AssignmentRejected::class) {
    $isian = $isi->call($this);
    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($this->pindah, $isian, $tanggal), $pesan, $galat);
})->with([
    'isinya sama' => [fn () => [], null, 'Tidak ada yang dikoreksi.'],
    'sama dengan sebelumnya' => [fn () => $this->unit, '2026-03-02', 'Tidak ada yang berubah dari penempatan sebelumnya.'],
    'golongan tidak sesuai alasan' => [fn () => ['position' => AlatUjiPenempatan::jabatan($this->badan, 5)], null, 'golongan yang lebih tinggi. Bila alasannya yang salah, batalkan perubahan ini, lalu catat ulang.'],
    'jabatan belum bergolongan' => [fn () => ['position' => AlatUjiPenempatan::jabatan($this->badan, 40, '2026-06-01')], null, 'Jabatan ini belum punya golongan'],
    'tanggal terpakai' => [fn () => $this->unitLain, '2026-02-01', 'sudah diubah pada tanggal yang sama'],
    'sebelum penempatan pertama' => [fn () => $this->unitLain, '2025-12-01', 'Tanggal ini sebelum penempatan pertama'],
    'rentang belum dikonfirmasi' => [fn () => ['confirmedThrough' => new DateTimeImmutable('2026-05-01')], '2026-03-05', 'dan seterusnya', AssignmentRangeUnconfirmed::class],
    'cabang nonaktif' => [fn () => ['branch' => Branch::factory()->for($this->badan)->create(['is_active' => false])], null, 'Cabang ini nonaktif', MasterDataRejected::class],
]);

it('menolak koreksi atas baris yang sudah dibatalkan, dan atas tanggal keluar', function () {
    $keluar = EmployeeAssignment::factory()->exited()->create(['employee_id' => $this->orang, 'effective_from' => '2026-04-01']);
    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($keluar, [...$this->unit, 'status' => AssignmentStatus::Active]), 'Keluar dan batal bergabung tidak bisa dikoreksi di sini.');

    app(VoidEmployeeAssignment::class)->handle($this->pindah);
    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($this->pindah, $this->unitLain), 'Penempatan ini sudah dikoreksi atau dibatalkan orang lain.');
});

it('memeriksa lagi penempatan sebelumnya hanya bila koreksinya membuatnya berlaku lebih lama', function () {
    $this->unit['branch']->forceFill(['is_active' => false])->save();

    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($this->pindah, tanggal: '2026-03-15'), 'Cabang ini nonaktif', MasterDataRejected::class);
    AlatUjiPenempatan::koreksi($this->pindah, $this->unitLain);
    expect(AlatUjiPenempatan::berlaku($this->orang)->count())->toBe(3);
});

it('menolak koreksi yang membentuk lingkaran atasan, dan baris lamanya tetap berlaku', function () {
    $bawahan = Employee::factory()->create();
    AlatUjiPenempatan::tulis($bawahan, '2026-01-01', $this->unit, ['manager_id' => $this->orang->id]);

    ($this->ditolak)(fn () => AlatUjiPenempatan::koreksi($this->pindah, ['manager' => $bawahan]), 'Rantai atasan karyawan ini melingkar mulai 1 Maret 2026');
    expect($this->pindah->fresh()->voided_at)->toBeNull();
});

it('mengirim satu event untuk satu koreksi, dengan tanggal yang lebih awal, dan tidak mengirimnya bila batal', function (string $tanggal, string $harapan) {
    $terkirim = [];
    Event::listen(function (AssignmentChanged $event) use (&$terkirim) {
        $terkirim[] = [$event->employeeId, $event->effectiveFrom->format('Y-m-d H:i')];
    });

    expect(fn () => DB::transaction(function () use ($tanggal) {
        AlatUjiPenempatan::koreksi($this->pindah, tanggal: $tanggal);
        throw new LogicException('batal');
    }))->toThrow(LogicException::class, 'batal')
        ->and(fn () => AlatUjiPenempatan::koreksi($this->pindah))->toThrow(AssignmentRejected::class)
        ->and($terkirim)->toBe([]);

    AlatUjiPenempatan::koreksi($this->pindah, tanggal: $tanggal);
    expect($terkirim)->toBe([[$this->orang->id, $harapan]]);
})->with([['2026-03-15', '2026-03-01 00:00'], ['2026-02-15', '2026-02-15 00:00']]);

it('menyalin atasan yang tidak disentuh dari baris yang salah, dan menerima alasan asli yang sudah nonaktif', function () {
    $atasan = Employee::factory()->create();
    AlatUjiPenempatan::tulis($atasan, '2026-01-01', $this->unit);
    $alasan = AssignmentReason::factory()->create();
    $salah = AlatUjiPenempatan::tulis($this->orang, '2026-04-01', $this->unitBaru, ['manager_id' => $atasan->id, 'reason_id' => $alasan->id]);
    app(SwitchAssignmentReason::class)->handle($alasan, false);

    expect(AlatUjiPenempatan::koreksi($salah, $this->unitLain)->managerId)->toBe($atasan->id);
});

it('hanya menerima satu dari dua koreksi yang bersamaan', function () {
    DB::rollBack();
    $salah = DB::transaction(fn () => AlatUjiPenempatan::tulis(Employee::factory()->create(), '2026-01-01', AlatUjiPenempatan::unit(), ['status' => AssignmentStatus::Onboarding]));
    $koreksi = fn (string $tanggal): string => 'Tests\Feature\Modules\Organization\AlatUjiPenempatan::koreksi('
        ."App\Modules\Organization\Models\EmployeeAssignment::findOrFail({$salah->id}), tanggal: '{$tanggal}');";

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($koreksi('2026-01-02')), $koreksi('2026-01-03')))->toStartWith('AssignmentRejected 0 Penempatan ini sudah dikoreksi')
        ->and(AlatUjiPenempatan::riwayat(Employee::query()->sole()))->toBe(['2026-01-02 onboarding']);
});

it('menolak tanda koreksi yang tidak sah di database', function (Closure $salah, string $penolak) {
    AlatUjiPenempatan::koreksi($this->pindah, $this->unitLain);

    expect(AlatUjiOrganisasi::penolak(fn () => AlatUjiPenempatan::tulis($this->orang, '2026-07-01', $this->unit, ['corrects_id' => $salah->call($this)])))->toBe($penolak);
})->with([
    'milik karyawan lain' => [fn () => EmployeeAssignment::factory()->voided()->create()->id, 'employee_assignments_corrects_id_foreign'],
    'sudah dikoreksi' => [fn () => $this->pindah->id, 'employee_assignments_corrects_id_unique'],
    'baris yang lebih baru' => [fn () => 999_999_999, 'employee_assignments_corrects_id_check'],
]);

it('melepas tanda koreksi saat migrasinya turun, dan memasangnya lagi saat naik', function () {
    $migrasi = require database_path('migrations/2026_12_31_000000_add_corrects_id_to_employee_assignments_table.php');

    $migrasi->down();
    expect(Schema::hasColumn('employee_assignments', 'corrects_id'))->toBeFalse();

    $migrasi->up();
    expect(Schema::hasColumn('employee_assignments', 'corrects_id'))->toBeTrue();
});
