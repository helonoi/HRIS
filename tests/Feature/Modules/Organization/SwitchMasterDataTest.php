<?php

use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Actions\SaveDepartment;
use App\Modules\Organization\Actions\SaveJobGrade;
use App\Modules\Organization\Actions\SaveLegalEntity;
use App\Modules\Organization\Actions\SavePosition;
use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Actions\SwitchMasterData;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('menonaktifkan data induk lalu mengaktifkannya lagi, dan mencatat keduanya', function (string $model) {
    [$data, $lain] = $model::factory()->count(2)->create();
    $ubah = app(SwitchMasterData::class);

    expect($ubah->handle($data, false)->is_active)->toBeFalse()
        ->and($model::query()->pluck('is_active', 'id')->all())->toEqual([$data->id => false, $lain->id => true])
        // Modelnya masih mengira datanya aktif, dan itu tidak boleh membuat perubahannya terlewat.
        ->and([$data->is_active, $ubah->handle($data, true)->is_active, $data->fresh()->is_active])->toBe([true, true, true])
        // Mengaktifkan yang sudah aktif tidak mengubah apa pun, jadi tidak tercatat.
        ->and($ubah->handle($data, true)->id)->toBe($data->id)
        ->and(array_slice(AlatUjiOrganisasi::riwayat($data), 1))->toEqual([
            ['updated', ['is_active' => true], ['is_active' => false]],
            ['updated', ['is_active' => false], ['is_active' => true]],
        ]);
})->with([LegalEntity::class, Branch::class, Department::class, Position::class, JobGrade::class]);

it('menolak menonaktifkan badan hukum sampai semua cabangnya nonaktif', function () {
    $badan = LegalEntity::factory()->create();
    [$cabang, $cabangLain] = Branch::factory()->count(2)->for($badan)->create();
    Branch::factory()->create();
    $ubah = app(SwitchMasterData::class);
    $ubah->handle($cabangLain, false);

    expect(fn () => $ubah->handle($badan, false))
        ->toThrow(MasterDataRejected::class, 'Badan hukum ini masih punya cabang aktif. Nonaktifkan cabangnya lebih dulu.')
        ->and($badan->fresh()->is_active)->toBeTrue()
        // Cabang aktif hanya menahan penonaktifan.
        ->and($ubah->handle($badan, true)->is_active)->toBeTrue();

    $ubah->handle($cabang, false);
    expect($ubah->handle($badan, false)->is_active)->toBeFalse();
});

it('menolak mengaktifkan cabang di badan hukum nonaktif', function () {
    $cabang = Branch::factory()->for(LegalEntity::factory()->state(['is_active' => false]))->create(['is_active' => false]);
    $ubah = app(SwitchMasterData::class);

    expect(fn () => $ubah->handle($cabang, true))
        ->toThrow(MasterDataRejected::class, 'Badan hukum ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.')
        ->and($cabang->fresh()->is_active)->toBeFalse()
        ->and($ubah->handle($cabang, false)->is_active)->toBeFalse();

    $ubah->handle($cabang->legalEntity, true);
    expect($ubah->handle($cabang, true)->is_active)->toBeTrue();
});

it('menolak data nonaktif atau terhapus dipilih untuk perubahan baru, walau modelnya masih mengira aktif', function (string $jenis, string $model, Closure $pilih, bool $dihapus) {
    $data = $model::factory()->create();
    $aksi = $pilih($data);
    $dihapus ? DB::table($data->getTable())->delete($data->id) : app(SwitchMasterData::class)->handle($data, false);
    $sebelum = AlatUjiOrganisasi::isiDataInduk();

    expect($aksi)->toThrow(MasterDataRejected::class, "{$jenis} ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.")
        ->and(AlatUjiOrganisasi::isiDataInduk())->toBe($sebelum);
})->with([
    'cabang baru' => ['Badan hukum', LegalEntity::class, fn (LegalEntity $b) => fn () => app(SaveBranch::class)->handle($b, 'Uji', BranchTimeZone::Jakarta)],
    'cabang pindahan' => ['Badan hukum', LegalEntity::class, function (LegalEntity $b) {
        $cabang = Branch::factory()->create();

        return fn () => app(SaveBranch::class)->handle($b, 'Uji', BranchTimeZone::Jakarta, $cabang);
    }],
])->with(['nonaktif' => false, 'terhapus' => true]);

it('tetap mengizinkan data nonaktif diperbaiki', function (string $model, Closure $simpan) {
    $data = $model::factory()->create(['is_active' => false]);
    $simpan($data);

    expect([$data->fresh()->name, $data->fresh()->is_active])->toBe(['Uji Baru', false]);
})->with([
    'badan hukum' => [LegalEntity::class, fn (LegalEntity $b) => app(SaveLegalEntity::class)->handle('Uji Baru', $b)],
    'cabang' => [Branch::class, function (Branch $c) {
        app(SwitchMasterData::class)->handle($c->legalEntity, false);
        app(SaveBranch::class)->handle($c->legalEntity, 'Uji Baru', BranchTimeZone::Jayapura, $c);
    }],
    'departemen' => [Department::class, fn (Department $d) => app(SaveDepartment::class)->handle('Uji Baru', $d)],
    'jabatan' => [Position::class, function (Position $j) {
        app(SavePosition::class)->handle('Uji Baru', $j);
        app(SetPositionGrade::class)->handle($j, JobGrade::factory()->create(), new DateTimeImmutable('2027-01-01'));
    }],
    'golongan' => [JobGrade::class, fn (JobGrade $g) => app(SaveJobGrade::class)->handle('Uji Baru', 5, $g)],
]);
