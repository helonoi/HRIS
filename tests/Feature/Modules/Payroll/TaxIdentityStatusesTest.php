<?php

use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use App\Modules\Payroll\Services\TaxIdentityStatuses;
use Illuminate\Support\Facades\DB;

/** Catatan yang tersimpan untuk karyawan ini, berkunci tanggal berlakunya. */
function riwayatIdentitasPajak(Employee $karyawan, array $status): Employee
{
    foreach ($status as $berlaku => $isi) {
        TaxIdentityRecord::factory()->for($karyawan)->create(['effective_from' => $berlaku, 'status' => $isi]);
    }

    return $karyawan;
}

/** @return list<TaxIdentityStatus> */
function bacaIdentitasPajak(Employee $karyawan, string ...$tanggal): array
{
    return array_values(array_map(fn (string $hari) => app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable($hari)), $tanggal));
}

it('membaca status sehari sebelum, tepat di hari, dan sehari sesudah pergantiannya', function () {
    // Disimpan tidak berurutan, supaya yang dipakai tanggal berlakunya, bukan urutan mencatatnya.
    $karyawan = riwayatIdentitasPajak(Employee::factory()->withNpwp()->create(), [
        '2027-07-01' => TaxIdentityStatus::OwnNpwp, '2027-01-01' => TaxIdentityStatus::NoValidIdentity,
    ]);

    expect(bacaIdentitasPajak($karyawan, '2026-12-31', '2027-01-01', '2027-01-02', '2027-06-30', '2027-07-01', '2027-07-02'))->toBe([
        TaxIdentityStatus::Unchecked, TaxIdentityStatus::NoValidIdentity, TaxIdentityStatus::NoValidIdentity,
        TaxIdentityStatus::NoValidIdentity, TaxIdentityStatus::OwnNpwp, TaxIdentityStatus::OwnNpwp,
    ]);
});

it('membaca tanggal yang tertulis di objek, tanpa menggesernya ke zona lain', function (string $zona) {
    $karyawan = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-01-01' => TaxIdentityStatus::NoValidIdentity]);

    expect(app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable('2027-01-01', new DateTimeZone($zona))))->toBe(TaxIdentityStatus::NoValidIdentity)
        ->and(app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable('2026-12-31', new DateTimeZone($zona))))->toBe(TaxIdentityStatus::Unchecked);
})->with(['Asia/Jayapura', 'America/New_York']);

it('membaca "belum diperiksa" bila tanpa catatan, apa pun NIK, NPWP, dan kewarganegaraannya', function (Closure $karyawan) {
    expect(bacaIdentitasPajak($karyawan(), '2027-01-01'))->toBe([TaxIdentityStatus::Unchecked]);
})->with([
    'WNI' => fn () => Employee::factory()->create(),
    'WNI dengan NPWP' => fn () => Employee::factory()->withNpwp()->create(),
    'WNA' => fn () => Employee::factory()->foreigner()->create(),
    'WNA dengan NIK dan NPWP' => fn () => Employee::factory()->foreigner()->withNpwp()->create(['nik' => '9971064506900054']),
]);

it('tidak memakai catatan yang dibatalkan, dan kembali ke catatan sebelumnya', function () {
    $karyawan = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-01-01' => TaxIdentityStatus::NoValidIdentity]);
    TaxIdentityRecord::factory()->for($karyawan)->voided()->create(['effective_from' => '2027-02-01']);

    expect(bacaIdentitasPajak($karyawan, '2027-03-01'))->toBe([TaxIdentityStatus::NoValidIdentity]);
});

it('menganggap belum diperiksa bila nomor yang disyaratkan statusnya dikosongkan belakangan', function (TaxIdentityStatus $status, string $kolom, string $kolomLain) {
    $karyawan = riwayatIdentitasPajak(Employee::factory()->foreigner()->withNpwp()->create(['nik' => '9971064506900055']), [
        '2027-01-01' => TaxIdentityStatus::NoValidIdentity, '2027-02-01' => $status,
    ]);
    $kosongkan = fn (string $nama) => app(SaveEmployee::class)->handle($karyawan->employee_number, 'Uji Satu', null, $karyawan->fresh(), [$nama => null]);

    $kosongkan($kolomLain);
    expect(bacaIdentitasPajak($karyawan, '2027-02-01'))->toBe([$status]);

    // Bukan kembali ke status sebelumnya, yang sudah tidak berlaku pada tanggal itu.
    $kosongkan($kolom);
    expect(bacaIdentitasPajak($karyawan, '2027-02-01', '2027-01-31'))->toBe([TaxIdentityStatus::Unchecked, TaxIdentityStatus::NoValidIdentity])
        ->and(app(TaxIdentityStatuses::class)->uncheckedIdsOn(new DateTimeImmutable('2027-02-01')))->toBe([$karyawan->id]);
})->with([
    [TaxIdentityStatus::RegisteredNik, 'nik', 'npwp_number'],
    [TaxIdentityStatus::OwnNpwp, 'npwp_number', 'nik'],
]);

it('membaca subjek pajak luar negeri tanpa NIK dan NPWP, dan perubahannya menurut tanggal', function () {
    $karyawan = riwayatIdentitasPajak(Employee::factory()->foreigner()->withNpwp()->create(), [
        '2027-01-01' => TaxIdentityStatus::ForeignTaxSubject, '2027-08-15' => TaxIdentityStatus::OwnNpwp,
    ]);
    $tanpaNomor = riwayatIdentitasPajak(Employee::factory()->foreigner()->create(), ['2027-01-01' => TaxIdentityStatus::ForeignTaxSubject]);

    expect(bacaIdentitasPajak($karyawan, '2027-08-14', '2027-08-15', '2027-08-16'))
        ->toBe([TaxIdentityStatus::ForeignTaxSubject, TaxIdentityStatus::OwnNpwp, TaxIdentityStatus::OwnNpwp])
        ->and(bacaIdentitasPajak($tanpaNomor, '2027-08-15'))->toBe([TaxIdentityStatus::ForeignTaxSubject]);
});

it('mendaftar karyawan yang belum diperiksa pada tanggal yang diminta, juga yang sudah keluar', function () {
    $tanpaCatatan = Employee::factory()->create();
    $mulaiFebruari = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-02-01' => TaxIdentityStatus::NoValidIdentity]);
    $sudah = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-01-01' => TaxIdentityStatus::RegisteredNik]);
    $tidakCocok = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-01-01' => TaxIdentityStatus::OwnNpwp]);
    $keluar = EmployeeAssignment::factory()->exited()->create(['effective_from' => '2026-06-01'])->employee_id;
    $dibatalkan = TaxIdentityRecord::factory()->voided()->create()->employee_id;
    // Baris yang diubah pindah ke belakang di PostgreSQL, jadi urutannya harus diminta.
    $tanpaCatatan->forceFill(['name' => 'Uji Urutan'])->save();
    $daftar = fn (string $hari): array => app(TaxIdentityStatuses::class)->uncheckedIdsOn(new DateTimeImmutable($hari));

    expect($daftar('2026-12-31'))->toBe([$tanpaCatatan->id, $mulaiFebruari->id, $sudah->id, $tidakCocok->id, $keluar, $dibatalkan])
        ->and($daftar('2027-01-31'))->toBe([$tanpaCatatan->id, $mulaiFebruari->id, $tidakCocok->id, $keluar, $dibatalkan])
        ->and($daftar('2027-02-01'))->toBe([$tanpaCatatan->id, $tidakCocok->id, $keluar, $dibatalkan]);
});

it('membaca banyak karyawan dengan jumlah query yang tetap, berkunci id karyawannya', function () {
    $orang = Employee::factory()->withNpwp()->count(5)->create();
    riwayatIdentitasPajak($orang[0], ['2027-01-01' => TaxIdentityStatus::OwnNpwp]);
    $jumlah = function (array $id): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(TaxIdentityStatuses::class)->statusesOn($id, new DateTimeImmutable('2027-01-01'));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect([$jumlah([$orang[0]->id]), $jumlah($orang->modelKeys())])->toBe([2, 2])
        ->and(app(TaxIdentityStatuses::class)->statusesOn($orang->modelKeys(), new DateTimeImmutable('2027-01-01')))->toEqual(
            [$orang[0]->id => TaxIdentityStatus::OwnNpwp] + array_fill_keys($orang->modelKeys(), TaxIdentityStatus::Unchecked))
        ->and(app(TaxIdentityStatuses::class)->statusesOn([], new DateTimeImmutable('2027-01-01')))->toBe([]);
});

it('menolak karyawan yang tidak ada dan tanggal yang membawa jam', function () {
    $layanan = app(TaxIdentityStatuses::class);
    $siang = new DateTimeImmutable('2027-01-01 12:00:00');

    expect(fn () => $layanan->statusOn(0, new DateTimeImmutable('2027-01-01')))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0')
        ->and(fn () => $layanan->statusesOn([], $siang))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->statusesOn([], new DateTimeImmutable('2027-01-01 00:00:00.000001')))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->uncheckedIdsOn($siang))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam');
});
