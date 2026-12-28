<?php

use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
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
        App\Modules\Organization\Models\AssignmentReason::query()->{$alasan}->sole(), App\Models\User::query()->firstOrFail(), ".var_export($dilihat, true).', null);';
}

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    DB::transaction(function () {
        $this->badanLain = LegalEntity::factory()->create();
        $this->baris = EmployeeAssignment::factory()->create(['effective_from' => '2026-01-01']);
        $this->orang = Employee::query()->sole();
        AssignmentReason::factory()->create();
        $this->tujuan = AlatUjiPenempatan::unit();
    });
});

it('menolak orang kedua yang menyimpan di tanggal yang sama, bukan menimpa', function () {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(perintahSimpanPenempatan('2026-11-01', $this->baris->id)), perintahSimpanPenempatan('2026-11-01', $this->baris->id));

    expect($hasil)->toStartWith('AssignmentRejected 0 Penempatan karyawan ini sudah berubah sejak halaman dibuka.')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-11-01 active']);
});

it('meminta konfirmasi ulang bila orang pertama menambah perubahan yang lebih baru', function () {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(perintahSimpanPenempatan('2026-12-01', $this->baris->id)), perintahSimpanPenempatan('2026-11-01', $this->baris->id));

    expect($hasil)->toStartWith('AssignmentRangeUnconfirmed 0 Perubahan ini berlaku mulai 1 November 2026 sampai 30 November 2026 saja')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-12-01 active']);
});

it('menolak penempatan pertama yang kedua', function () {
    $baru = Employee::factory()->create();
    $simpan = perintahSimpanPenempatan('2026-11-01', null, 'Onboarding', "where('code', 'initial_placement')");

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($simpan), $simpan))->toStartWith('AssignmentRejected 0 Penempatan karyawan ini sudah berubah')
        ->and(AlatUjiPenempatan::riwayat($baru))->toBe(['2026-11-01 onboarding']);
});

/** Perintah yang membuat unit tujuan tidak bisa dipakai lagi. */
const PERINTAH_UJI_CABUT_UNIT = [
    'badan hukum' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\LegalEntity::query()->latest("id")->firstOrFail(), false);',
    'cabang' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Branch::query()->latest("id")->firstOrFail(), false);',
    'departemen' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Department::query()->latest("id")->firstOrFail(), false);',
    'jabatan' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Position::query()->latest("id")->firstOrFail(), false);',
    'penanda departemen' => 'app(App\Modules\Organization\Actions\DeactivateDepartmentMark::class)->handle(App\Modules\Organization\Models\LegalEntityDepartment::query()->latest("id")->firstOrFail());',
    'penanda jabatan' => 'app(App\Modules\Organization\Actions\DeactivatePositionMark::class)->handle(App\Modules\Organization\Models\LegalEntityPosition::query()->latest("id")->firstOrFail());',
    'alasan' => 'app(App\Modules\Organization\Actions\SwitchAssignmentReason::class)->handle(App\Modules\Organization\Models\AssignmentReason::query()->whereNull("code")->sole(), false);',
];

it('menolak unit atau alasan yang sedang dinonaktifkan orang lain', function (string $cabut, string $pesan) {
    // Badan hukum hanya bisa dinonaktifkan bila cabangnya sudah nonaktif.
    $cabut !== 'badan hukum' || $this->tujuan['branch']->forceFill(['is_active' => false])->save();
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_CABUT_UNIT[$cabut]), perintahSimpanPenempatan('2026-11-01', $this->baris->id));

    expect($hasil)->toStartWith($pesan)
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active']);
})->with([
    ['badan hukum', 'MasterDataRejected 0 Badan hukum ini nonaktif'],
    ['cabang', 'MasterDataRejected 0 Cabang ini nonaktif'],
    ['departemen', 'MasterDataRejected 0 Departemen ini nonaktif'],
    ['jabatan', 'MasterDataRejected 0 Jabatan ini nonaktif'],
    ['penanda departemen', 'MasterDataRejected 0 Departemen ini tidak dipakai di badan hukum itu'],
    ['penanda jabatan', 'MasterDataRejected 0 Jabatan ini tidak dipakai di badan hukum itu'],
    ['alasan', 'AssignmentRejected 0 Alasan ini nonaktif'],
]);

it('menahan penonaktifan unit dan alasan sampai penempatannya tersimpan', function (string $cabut) {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(perintahSimpanPenempatan('2026-11-01', $this->baris->id)), PERINTAH_UJI_CABUT_UNIT[$cabut]);

    // Badan hukum menunggu lebih dulu, lalu ditolak karena cabangnya masih aktif.
    expect($hasil)->toStartWith($cabut === 'badan hukum' ? 'MasterDataRejected 0 Badan hukum ini masih punya cabang aktif.' : 'DITERIMA')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active', '2026-11-01 active']);
})->with(array_keys(PERINTAH_UJI_CABUT_UNIT));

it('menolak cabang yang sedang dipindah orang lain ke badan hukum lain', function () {
    $pindahkan = fn () => app(SaveBranch::class)->handle($this->badanLain, 'Cabang Pindahan', BranchTimeZone::Jakarta, Branch::query()->findOrFail($this->tujuan['branch']->id));

    expect(AlatUjiOrganisasi::bersamaan($pindahkan, perintahSimpanPenempatan('2026-11-01', $this->baris->id)))->toStartWith('MasterDataRejected 0 Cabang ini milik badan hukum lain.')
        ->and(AlatUjiPenempatan::riwayat($this->orang))->toBe(['2026-01-01 active']);
});

it('menahan pemindahan cabang sampai penempatannya tersimpan, lalu menolaknya', function () {
    $pindahkan = "app(App\Modules\Organization\Actions\SaveBranch::class)->handle(App\Modules\Organization\Models\LegalEntity::query()->findOrFail({$this->badanLain->id}),
        'Cabang Pindahan', App\Modules\Organization\Contracts\BranchTimeZone::Jakarta, App\Modules\Organization\Models\Branch::query()->latest('id')->firstOrFail());";

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval(perintahSimpanPenempatan('2026-11-01', $this->baris->id)), $pindahkan))
        ->toStartWith('MasterDataRejected 0 Cabang ini sudah dipakai di penempatan karyawan')
        ->and(Branch::query()->findOrFail($this->tujuan['branch']->id)->legal_entity_id)->toBe($this->tujuan['legalEntity']->id);
});

it('hanya menyimpan satu bila dua orang saling dijadikan atasan bersamaan', function (string $kedua, string $pesan) {
    [$satu, $dua] = Employee::factory()->count(2)->create()->each(fn (Employee $baru) => AlatUjiPenempatan::tulis($baru, '2026-01-01', $this->tujuan))->all();
    $ganti = fn (Employee $siapa, Employee $atasan, string $tanggal): string => 'Tests\Feature\Modules\Organization\AlatUjiPenempatan::gantiAtasan('
        ."App\Modules\Organization\Models\Employee::findOrFail({$siapa->id}), App\Modules\Organization\Models\Employee::findOrFail({$atasan->id}), '{$tanggal}');";

    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval($ganti($satu, $dua, '2026-11-01')), $ganti($dua, $satu, $kedua));

    expect($hasil)->toStartWith("AssignmentRejected 0 Rantai atasan karyawan ini melingkar mulai {$pesan}, ")
        ->and(AlatUjiPenempatan::berlaku($satu)->pluck('manager_id')->all())->toBe([null, $dua->id])
        ->and(AlatUjiPenempatan::berlaku($dua)->pluck('manager_id')->all())->toBe([null]);
})->with([['2026-11-01', '1 November 2026'], ['2026-10-01', '1 November 2026'], ['2026-12-01', '1 Desember 2026']]);
