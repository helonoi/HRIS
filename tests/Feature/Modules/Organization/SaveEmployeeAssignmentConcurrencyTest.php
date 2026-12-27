<?php

use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Penyimpanan penempatan yang bersamaan dengan perubahan orang lain, dengan dua proses dan dua koneksi sungguhan.
 */

/** Perintah PHP yang bisa dijalankan kedua proses. Unit yang dituju selalu yang berid terbesar. */
function perintahSimpanPenempatan(string $tanggal, ?int $dilihat, string $status = 'Active', string $alasan = "whereNull('code')"): string
{
    $terbaru = fn (string $model): string => "App\Modules\Organization\Models\\{$model}::query()->latest('id')->firstOrFail()";

    return "app(App\Modules\Organization\Actions\SaveEmployeeAssignment::class)->handle({$terbaru('Employee')}, new DateTimeImmutable('{$tanggal}'),
        App\Modules\Organization\Contracts\AssignmentStatus::{$status}, {$terbaru('LegalEntity')}, {$terbaru('Branch')}, {$terbaru('Department')}, {$terbaru('Position')},
        App\Modules\Organization\Models\AssignmentReason::query()->{$alasan}->sole(), App\Models\User::query()->firstOrFail(), ".var_export($dilihat, true).');';
}

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    DB::transaction(function () {
        $this->baris = EmployeeAssignment::factory()->create(['effective_from' => '2026-01-01']);
        $this->orang = Employee::query()->sole();
        AssignmentReason::factory()->create();
        AlatUjiPenempatan::unit();
    });
});

it('menolak orang kedua yang menyimpan di tanggal yang sama, bukan menimpa', function () {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(perintahSimpanPenempatan('2026-11-01', $this->baris->id)), perintahSimpanPenempatan('2026-11-01', $this->baris->id));

    expect($hasil)->toStartWith('AssignmentRejected 0 Penempatan karyawan ini sudah berubah sejak halaman dibuka.')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-11-01 active']);
});

it('menolak penempatan pertama yang kedua', function () {
    $baru = Employee::factory()->create();
    $simpan = perintahSimpanPenempatan('2026-11-01', null, 'Onboarding', "where('code', 'initial_placement')");

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($simpan), $simpan))->toStartWith('AssignmentRejected 0 Penempatan karyawan ini sudah berubah')
        ->and(AlatUjiPenempatan::riwayat($baru))->toBe(['2026-11-01 onboarding']);
});
