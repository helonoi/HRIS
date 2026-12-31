<?php

use App\Models\User;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Actions\RecordTaxIdentity;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Dua orang yang menyimpan bersamaan, dengan dua proses PHP dan dua koneksi database sungguhan.
 */

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    // WNA yang sudah punya NIK, karena NIK WNI tidak bisa dikosongkan.
    $this->karyawan = Employee::factory()->foreigner()->withNpwp()->create(['nik' => '9971064506900053']);
    $this->pencatat = User::factory()->create();
});

/** Kode PHP orang kedua untuk mencatat status ini. */
function catatOrangKedua(string $status, string $berlaku): string
{
    return "app(App\Modules\Payroll\Actions\RecordTaxIdentity::class)->handle(App\Modules\Organization\Models\Employee::sole(),
        App\Modules\Payroll\Enums\TaxIdentityStatus::{$status}, new DateTimeImmutable('{$berlaku}'), new DateTimeImmutable('2026-12-01'), App\Models\User::sole());";
}

it('menolak catatan kedua di tanggal berlaku yang sama bila dua orang menyimpan bersamaan', function () {
    $hasil = AlatUjiOrganisasi::bersamaan(
        fn () => app(RecordTaxIdentity::class)->handle($this->karyawan, TaxIdentityStatus::OwnNpwp, new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2026-12-01'), $this->pencatat),
        catatOrangKedua('NoValidIdentity', '2027-01-01'),
    );

    expect($hasil)->toStartWith('TaxIdentityRejected 0 Status identitas pajak karyawan ini sudah dicatat untuk tanggal berlaku yang sama.')
        ->and(TaxIdentityRecord::query()->sole()->status)->toBe(TaxIdentityStatus::OwnNpwp);
});

it('menolak status yang nomornya sedang dikosongkan orang lain', function (string $kolom, string $status, string $nomor) {
    $hasil = AlatUjiOrganisasi::bersamaan(
        fn () => app(SaveEmployee::class)->handle($this->karyawan->employee_number, 'Uji Satu', null, $this->karyawan, [$kolom => null]),
        catatOrangKedua($status, '2027-01-01'),
    );

    expect($hasil)->toStartWith("TaxIdentityRejected 0 Status ini tidak cocok, karena {$nomor} karyawan ini kosong.")
        ->and(TaxIdentityRecord::query()->count())->toBe(0);
})->with([['nik', 'RegisteredNik', 'NIK'], ['npwp_number', 'OwnNpwp', 'NPWP']]);
