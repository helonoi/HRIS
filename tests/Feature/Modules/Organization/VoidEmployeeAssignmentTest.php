<?php

use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Pembatalan penempatan tanpa pengganti, dan event-nya. Riwayat contohnya: onboarding 1 Januari, aktif 1 Februari, lalu
 * pindah unit 1 Maret 2026.
 */

beforeEach(function () {
    [$this->unit, $this->unitBaru] = [AlatUjiPenempatan::unit(), AlatUjiPenempatan::unit()];
    $this->reorganisasi = ['reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Reorganization)->id];
    $this->orang = Employee::factory()->create();
    $this->awal = AlatUjiPenempatan::tulis($this->orang, '2026-01-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);
    $this->aktif = AlatUjiPenempatan::tulis($this->orang, '2026-02-01', $this->unit);
    $this->pindah = AlatUjiPenempatan::tulis($this->orang, '2026-03-01', $this->unitBaru, $this->reorganisasi);
    $this->batalkan = fn (EmployeeAssignment $baris) => app(VoidEmployeeAssignment::class)->handle($baris);
    $this->ditolak = function (EmployeeAssignment $baris, string $pesan, string $galat = AssignmentRejected::class) {
        $isi = fn (): array => [DB::table('employee_assignments')->orderBy('id')->get()->toArray(), DB::table('audits')->count()];
        $semula = $isi();
        expect(fn () => ($this->batalkan)($baris))->toThrow($galat, $pesan)->and($isi())->toEqual($semula);
    };
});

it('mengeluarkan baris yang dibatalkan dari riwayat karier, tetapi isinya tetap tersimpan', function () {
    $semula = $this->pindah->fresh()->getAttributes();
    ($this->batalkan)($this->pindah);
    $jejak = $this->pindah->fresh();

    expect(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 onboarding', '2026-02-01 active'])
        ->and($jejak->voided_at)->not->toBeNull()
        ->and([...$jejak->getAttributes(), 'voided_at' => null])->toBe($semula)
        ->and(AlatUjiOrganisasi::riwayat($jejak)[1][0])->toBe('updated');
});

it('menolak membatalkan penempatan pertama, dan baris yang sudah dibatalkan', function () {
    ($this->ditolak)($this->awal, 'Penempatan pertama tidak bisa dibatalkan, hanya bisa dikoreksi.');

    ($this->batalkan)($this->pindah);
    ($this->ditolak)($this->pindah, 'Penempatan ini sudah dikoreksi atau dibatalkan orang lain.');
});

it('membatalkan tanggal keluar dan masuk lagi, satu per satu', function () {
    $keluar = EmployeeAssignment::factory()->exited()->create(['employee_id' => $this->orang, 'effective_from' => '2026-04-01']);
    $masukLagi = AlatUjiPenempatan::tulis($this->orang, '2026-05-01', $this->unit, ['status' => AssignmentStatus::Onboarding]);

    // Tanpa tanggal keluarnya, karyawan aktif kembali menjadi onboarding.
    ($this->ditolak)($keluar, 'Perubahan mulai 1 Mei 2026 tidak lagi sesuai dengan status sebelumnya.');
    ($this->batalkan)($masukLagi);
    ($this->batalkan)($keluar);
    expect(AlatUjiPenempatan::berlaku($this->orang)->get()->last()->id)->toBe($this->pindah->id);
});

it('menolak pembatalan yang membuat perubahan berikutnya tidak masuk akal', function () {
    ($this->ditolak)($this->aktif, 'Perubahan mulai 1 Maret 2026 tidak lagi sesuai dengan status sebelumnya. Koreksi atau batalkan perubahan itu lebih dulu.');
});

it('memeriksa lagi unit penempatan sebelumnya', function () {
    $this->unit['branch']->forceFill(['is_active' => false])->save();

    ($this->ditolak)($this->pindah, 'Cabang ini nonaktif', MasterDataRejected::class);
});

it('memeriksa lagi golongan penempatan sebelumnya', function () {
    PositionGrade::query()->where('position_id', $this->unit['position']->id)->sole()->forceFill(['voided_at' => now()])->save();
    PositionGrade::factory()->for($this->unit['position'])->create(['effective_from' => '2026-03-02']);

    ($this->ditolak)($this->pindah, 'Jabatan di penempatan sebelumnya belum punya golongan pada tanggal ini.');
});

it('menolak pembatalan yang membentuk lingkaran atasan', function () {
    // Orang ini menjadi bawahan sampai 31 Maret, dan sejak 1 April menjadi atasan orang yang sama.
    $lain = Employee::factory()->create();
    AlatUjiPenempatan::tulis($lain, '2026-01-01', $this->unit);
    AlatUjiPenempatan::tulis($this->orang, '2026-03-15', $this->unit, [...$this->reorganisasi, 'manager_id' => $lain->id]);
    $tanpaAtasan = AlatUjiPenempatan::tulis($this->orang, '2026-04-01', $this->unit, $this->reorganisasi);
    AlatUjiPenempatan::tulis($lain, '2026-04-01', $this->unit, [...$this->reorganisasi, 'manager_id' => $this->orang->id]);

    ($this->ditolak)($tanpaAtasan, 'Rantai atasan karyawan ini melingkar mulai 1 April 2026');
});

it('mengirim event berisi id karyawan dan tanggal mulai saja, sesudah transaksi pemanggil selesai', function () {
    $terkirim = [];
    Event::listen(function (AssignmentChanged $event) use (&$terkirim) {
        $terkirim[] = get_object_vars($event);
    });
    $ubah = function () {
        AlatUjiPenempatan::simpan($this->orang, '2026-05-01', $this->unit);
        ($this->batalkan)($this->pindah);
    };

    // Dibatalkan pemanggil, sesudah kedua Action selesai tanpa galat.
    expect(fn () => DB::transaction(function () use ($ubah) {
        $ubah();
        throw new LogicException('batal');
    }))->toThrow(LogicException::class, 'batal')->and($terkirim)->toBe([]);

    // Ditolak oleh Action sendiri.
    ($this->ditolak)($this->awal, 'Penempatan pertama');
    expect($terkirim)->toBe([]);

    DB::transaction(function () use ($ubah, &$terkirim) {
        $ubah();
        expect($terkirim)->toBe([]);
    });

    expect($terkirim)->toEqual([
        ['employeeId' => $this->orang->id, 'effectiveFrom' => new DateTimeImmutable('2026-05-01')],
        ['employeeId' => $this->orang->id, 'effectiveFrom' => new DateTimeImmutable('2026-03-01')],
    ]);
});

it('hanya menerima satu dari dua pembatalan yang bersamaan', function () {
    DB::rollBack();
    $salah = DB::transaction(function (): EmployeeAssignment {
        [$orang, $unit] = [Employee::factory()->create(), AlatUjiPenempatan::unit()];
        AlatUjiPenempatan::tulis($orang, '2026-01-01', $unit, ['status' => AssignmentStatus::Onboarding]);

        return AlatUjiPenempatan::tulis($orang, '2026-02-01', $unit);
    });
    $perintah = "app(App\Modules\Organization\Actions\VoidEmployeeAssignment::class)->handle(App\Modules\Organization\Models\EmployeeAssignment::findOrFail({$salah->id}));";

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($perintah), $perintah))->toStartWith('AssignmentRejected 0 Penempatan ini sudah dikoreksi')
        ->and(AlatUjiPenempatan::riwayat(Employee::query()->sole()))->toBe(['2026-01-01 onboarding']);
});
