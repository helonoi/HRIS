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

/**
 * Dibaca pada $hariIni.
 *
 * @return list<TaxIdentityStatus>
 */
function bacaIdentitasPajakPada(string $hariIni, Employee $karyawan, string ...$tanggal): array
{
    return array_values(array_map(fn (string $hari) => app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable($hari), new DateTimeImmutable($hariIni)), $tanggal));
}

/**
 * Dibaca sebelum semua catatannya digantikan, jadi semuanya masih dicocokkan dengan data karyawannya.
 *
 * @return list<TaxIdentityStatus>
 */
function bacaIdentitasPajak(Employee $karyawan, string ...$tanggal): array
{
    return bacaIdentitasPajakPada('2026-12-31', $karyawan, ...$tanggal);
}

function kosongkanNomor(Employee $karyawan, string $kolom): void
{
    app(SaveEmployee::class)->handle($karyawan->employee_number, 'Uji Satu', null, $karyawan->fresh(), [$kolom => null]);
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

    expect(app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable('2027-01-01', new DateTimeZone($zona)), new DateTimeImmutable('2027-01-01')))->toBe(TaxIdentityStatus::NoValidIdentity)
        ->and(app(TaxIdentityStatuses::class)->statusOn($karyawan->id, new DateTimeImmutable('2026-12-31', new DateTimeZone($zona)), new DateTimeImmutable('2027-01-01')))->toBe(TaxIdentityStatus::Unchecked);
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

    kosongkanNomor($karyawan, $kolomLain);
    expect(bacaIdentitasPajak($karyawan, '2027-02-01'))->toBe([$status]);

    // Bukan kembali ke status sebelumnya, yang sudah tidak berlaku pada tanggal itu.
    kosongkanNomor($karyawan, $kolom);
    expect(bacaIdentitasPajak($karyawan, '2027-02-01', '2027-01-31'))->toBe([TaxIdentityStatus::Unchecked, TaxIdentityStatus::NoValidIdentity])
        ->and(app(TaxIdentityStatuses::class)->uncheckedIdsOn(new DateTimeImmutable('2027-02-01'), new DateTimeImmutable('2027-02-01')))->toBe([$karyawan->id]);
})->with([
    [TaxIdentityStatus::RegisteredNik, 'nik', 'npwp_number'],
    [TaxIdentityStatus::OwnNpwp, 'npwp_number', 'nik'],
]);

it('membaca status yang sudah digantikan apa adanya, walau nomornya dikosongkan belakangan', function () {
    // Contoh di issue #215: WNA memakai NPWP sendiri sejak Maret, mendapat NIK di bulan Juni, lalu NPWP-nya dikosongkan.
    $wna = riwayatIdentitasPajak(Employee::factory()->foreigner()->withNpwp()->create(['nik' => '9971064506900056']), ['2027-03-01' => TaxIdentityStatus::OwnNpwp]);
    $baca = fn (): array => bacaIdentitasPajakPada('2027-06-10', $wna, '2027-02-28', '2027-03-01', '2027-05-31', '2027-06-01', '2027-06-10');
    $perluDiperiksa = fn (string $hari): array => app(TaxIdentityStatuses::class)->uncheckedIdsOn(new DateTimeImmutable($hari), new DateTimeImmutable('2027-06-10'));
    kosongkanNomor($wna, 'npwp_number');

    expect($baca())->toBe(array_fill(0, 5, TaxIdentityStatus::Unchecked))
        ->and($perluDiperiksa('2027-03-01'))->toBe([$wna->id]);

    riwayatIdentitasPajak($wna, ['2027-06-01' => TaxIdentityStatus::RegisteredNik]);
    expect($baca())->toBe([
        TaxIdentityStatus::Unchecked, TaxIdentityStatus::OwnNpwp, TaxIdentityStatus::OwnNpwp,
        TaxIdentityStatus::RegisteredNik, TaxIdentityStatus::RegisteredNik,
    ])->and($perluDiperiksa('2027-03-01'))->toBe([]);
});

it('baru menganggap status digantikan mulai tanggal berlaku penggantinya', function () {
    $wna = riwayatIdentitasPajak(Employee::factory()->foreigner()->create(['nik' => '9971064506900057']), [
        '2027-03-01' => TaxIdentityStatus::OwnNpwp, '2027-06-01' => TaxIdentityStatus::RegisteredNik,
    ]);

    expect(bacaIdentitasPajakPada('2027-05-31', $wna, '2027-03-01', '2027-06-01'))->toBe([TaxIdentityStatus::Unchecked, TaxIdentityStatus::RegisteredNik])
        ->and(bacaIdentitasPajakPada('2027-06-01', $wna, '2027-03-01'))->toBe([TaxIdentityStatus::OwnNpwp]);
});

it('tidak menganggap status digantikan oleh catatan yang dibatalkan atau milik karyawan lain', function () {
    $karyawan = riwayatIdentitasPajak(Employee::factory()->create(), ['2027-03-01' => TaxIdentityStatus::OwnNpwp]);
    TaxIdentityRecord::factory()->for($karyawan)->voided()->create(['effective_from' => '2027-04-01']);
    riwayatIdentitasPajak(Employee::factory()->create(), ['2027-04-01' => TaxIdentityStatus::RegisteredNik]);

    expect(bacaIdentitasPajakPada('2027-06-10', $karyawan, '2027-03-01'))->toBe([TaxIdentityStatus::Unchecked]);
});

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
    $daftar = fn (string $hari): array => app(TaxIdentityStatuses::class)->uncheckedIdsOn(new DateTimeImmutable($hari), new DateTimeImmutable('2027-02-01'));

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
        app(TaxIdentityStatuses::class)->statusesOn($id, new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-01'));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect([$jumlah([$orang[0]->id]), $jumlah($orang->modelKeys())])->toBe([2, 2])
        ->and(app(TaxIdentityStatuses::class)->statusesOn($orang->modelKeys(), new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-01')))->toEqual(
            [$orang[0]->id => TaxIdentityStatus::OwnNpwp] + array_fill_keys($orang->modelKeys(), TaxIdentityStatus::Unchecked))
        ->and(app(TaxIdentityStatuses::class)->statusesOn([], new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-01')))->toBe([]);
});

it('menolak karyawan yang tidak ada dan tanggal yang membawa jam', function () {
    $layanan = app(TaxIdentityStatuses::class);
    [$pagi, $siang] = [new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-01 12:00:00')];

    expect(fn () => $layanan->statusOn(0, $pagi, $pagi))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0')
        ->and(fn () => $layanan->statusesOn([], $siang, $pagi))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->statusesOn([], new DateTimeImmutable('2027-01-01 00:00:00.000001'), $pagi))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->statusesOn([], $pagi, $siang))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->uncheckedIdsOn($siang, $pagi))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam')
        ->and(fn () => $layanan->uncheckedIdsOn($pagi, $siang))->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam');
});
