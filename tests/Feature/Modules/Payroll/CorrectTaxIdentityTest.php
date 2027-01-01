<?php

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Actions\CorrectTaxIdentity;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Exceptions\TaxIdentityRejected;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use App\Modules\Payroll\Services\TaxIdentityStatuses;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

beforeEach(fn () => $this->travelTo('2027-03-15 08:30:00'));

function koreksiIdentitasPajak(TaxIdentityRecord $salah, TaxIdentityStatus $status, string $berlaku, string $diperiksa = '2027-03-10'): TaxIdentityRecord
{
    return app(CorrectTaxIdentity::class)->handle($salah, $status, new DateTimeImmutable($berlaku), new DateTimeImmutable($diperiksa), User::factory()->create(), new DateTimeImmutable('2027-03-15'));
}

it('membatalkan catatan yang salah tanpa menghapusnya, dan menambah penggantinya, juga di tanggal yang sama', function (string $berlaku) {
    $salah = TaxIdentityRecord::factory()->create();
    $ganti = koreksiIdentitasPajak($salah, TaxIdentityStatus::NoValidIdentity, $berlaku);

    expect(DB::table('tax_identity_records')->orderBy('id')->get()->map(fn (stdClass $baris) => array_values((array) $baris))->all())->toBe([
        [$salah->id, $salah->employee_id, '2027-01-01', 'registered_nik', '2027-03-15', $salah->recorder_id, '2027-03-15 08:30:00+00', '2027-03-15 08:30:00+00'],
        [$ganti->id, $salah->employee_id, $berlaku, 'no_valid_identity', '2027-03-10', $ganti->recorder_id, null, '2027-03-15 08:30:00+00'],
    ])
        ->and($ganti->recorder_id)->not->toBe($salah->recorder_id)
        ->and(AlatUjiOrganisasi::riwayat($salah)[1])->toEqual(['updated', ['voided_at' => null], ['voided_at' => '2027-03-15 08:30:00']])
        ->and(AlatUjiOrganisasi::riwayat($ganti))->toHaveCount(1)
        ->and(app(TaxIdentityStatuses::class)->statusOn($salah->employee_id, new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-03-15')))->toBe(TaxIdentityStatus::NoValidIdentity);
})->with(['2027-01-01', '2026-12-31']);

it('membaca lagi catatan sebelumnya bila tanggal berlakunya dipindah ke hari sesudahnya', function () {
    $awal = TaxIdentityRecord::factory()->create(['status' => TaxIdentityStatus::NoValidIdentity]);
    $salah = TaxIdentityRecord::factory()->for($awal->employee)->create(['effective_from' => '2027-02-01']);
    koreksiIdentitasPajak($salah, TaxIdentityStatus::RegisteredNik, '2027-03-01');
    $baca = fn (string $hari) => app(TaxIdentityStatuses::class)->statusOn($awal->employee_id, new DateTimeImmutable($hari), new DateTimeImmutable('2027-03-15'));

    expect([$baca('2027-02-01'), $baca('2027-02-28'), $baca('2027-03-01')])
        ->toBe([TaxIdentityStatus::NoValidIdentity, TaxIdentityStatus::NoValidIdentity, TaxIdentityStatus::RegisteredNik]);
});

it('menerima koreksi status lama yang nomornya sekarang kosong, hanya bila catatan lain menggantikannya', function () {
    $lama = TaxIdentityRecord::factory()->create();
    $terakhir = TaxIdentityRecord::factory()->for($lama->employee)->create(['effective_from' => '2027-02-01']);

    expect(koreksiIdentitasPajak($lama, TaxIdentityStatus::OwnNpwp, '2027-01-01')->fresh()->status)->toBe(TaxIdentityStatus::OwnNpwp)
        // Yang dikoreksi sendiri tidak dihitung sebagai penggantinya, walau tanggal berlakunya dimajukan.
        ->and(fn () => koreksiIdentitasPajak($terakhir, TaxIdentityStatus::OwnNpwp, '2027-01-15'))->toThrow(TaxIdentityRejected::class, 'NPWP karyawan ini kosong.');
});

it('menolak mengoreksi catatan yang sudah dibatalkan, walau model yang diterima masih basi', function () {
    $basi = TaxIdentityRecord::factory()->create();
    koreksiIdentitasPajak($basi, TaxIdentityStatus::NoValidIdentity, '2027-01-01');

    expect(fn () => koreksiIdentitasPajak($basi, TaxIdentityStatus::RegisteredNik, '2027-02-01'))
        ->toThrow(TaxIdentityRejected::class, 'Catatan ini sudah dikoreksi orang lain.')
        ->and(TaxIdentityRecord::query()->count())->toBe(2);
});

it('tidak memindahkan catatan ke karyawan lain bila pemilik di model yang diterima keliru', function () {
    $keliru = TaxIdentityRecord::factory()->create();
    $keliru->forceFill(['employee_id' => Employee::factory()->create()->id]);

    expect(fn () => koreksiIdentitasPajak($keliru, TaxIdentityStatus::NoValidIdentity, '2027-01-01'))->toThrow(ModelNotFoundException::class)
        ->and(TaxIdentityRecord::query()->whereNull('voided_at')->pluck('employee_id')->all())->toBe([$keliru->getOriginal('employee_id')]);
});

it('membiarkan catatan lama tetap berlaku bila penggantinya ditolak', function (TaxIdentityStatus $status, string $berlaku, string $diperiksa, string $galat, string $pesan) {
    $lama = TaxIdentityRecord::factory()->for(Employee::factory())->create();
    TaxIdentityRecord::factory()->for($lama->employee)->create(['effective_from' => '2027-02-01']);

    expect(fn () => koreksiIdentitasPajak($lama, $status, $berlaku, $diperiksa))->toThrow($galat, $pesan)
        ->and(TaxIdentityRecord::query()->whereNull('voided_at')->count())->toBe(2)
        ->and(TaxIdentityRecord::query()->count())->toBe(2)
        ->and(AlatUjiOrganisasi::riwayat($lama))->toHaveCount(1);
})->with([
    'tanggal sudah dipakai' => [TaxIdentityStatus::NoValidIdentity, '2027-02-01', '2027-03-10', TaxIdentityRejected::class, 'tanggal berlaku yang sama'],
    'NPWP kosong' => [TaxIdentityStatus::OwnNpwp, '2027-02-02', '2027-03-10', TaxIdentityRejected::class, 'NPWP karyawan ini kosong'],
    'tanggal periksa besok' => [TaxIdentityStatus::NoValidIdentity, '2027-01-01', '2027-03-16', TaxIdentityRejected::class, 'tidak boleh di masa depan'],
    'belum diperiksa' => [TaxIdentityStatus::Unchecked, '2027-01-01', '2027-03-10', TaxIdentityRejected::class, 'bukan hasil pemeriksaan'],
    'tanggal berjam' => [TaxIdentityStatus::NoValidIdentity, '2027-01-01 07:00:00', '2027-03-10', InvalidArgumentException::class, 'tidak boleh membawa jam'],
]);
