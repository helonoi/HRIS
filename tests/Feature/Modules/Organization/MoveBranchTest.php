<?php

use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Cabang yang sudah dipakai penempatan terikat pada badan hukumnya. Cabang yang belum dipakai diuji di BranchTest.
 */

beforeEach(function () {
    $this->tujuan = LegalEntity::factory()->create();
    $this->simpan = fn (LegalEntity $badan, Branch $cabang) => app(SaveBranch::class)->handle($badan, 'Cabang Baru', BranchTimeZone::Makassar, $cabang);
});

it('menolak cabang yang sudah dipakai penempatan dipindah ke badan hukum lain, juga bila barisnya dibatalkan', function (string $bentuk) {
    $cabang = Branch::query()->findOrFail(EmployeeAssignment::factory()->{$bentuk}()->create()->branch_id);
    $semula = DB::table('branches')->find($cabang->id);

    expect(fn () => ($this->simpan)($this->tujuan, $cabang))->toThrow(MasterDataRejected::class,
        'Cabang ini sudah dipakai di penempatan karyawan, jadi tidak bisa dipindah ke badan hukum lain. Buat cabang baru di sana.')
        ->and(DB::table('branches')->find($cabang->id))->toEqual($semula);
})->with(['onboarding', 'voided']);

it('tetap bisa mengubah nama dan zona waktu cabang yang sudah dipakai, dan memindah cabang yang belum dipakai', function () {
    $dipakai = Branch::query()->findOrFail(EmployeeAssignment::factory()->create()->branch_id);
    $belum = Branch::factory()->for($dipakai->legalEntity)->create();

    ($this->simpan)($dipakai->legalEntity, $dipakai);
    ($this->simpan)($this->tujuan, $belum);

    expect([$dipakai->fresh()->name, $dipakai->fresh()->time_zone])->toBe(['Cabang Baru', BranchTimeZone::Makassar])
        ->and($belum->fresh()->legal_entity_id)->toBe($this->tujuan->id);
});

it('tidak menyebut penolakan foreign key lain sebagai cabang yang sudah dipakai', function () {
    $cabang = Branch::factory()->create();
    Schema::create('uji_rujukan', function ($tabel) {
        $tabel->bigInteger('branch_id');
        $tabel->bigInteger('legal_entity_id');
        $tabel->foreign(['branch_id', 'legal_entity_id'], 'uji_rujukan_foreign')->references(['id', 'legal_entity_id'])->on('branches');
    });
    DB::table('uji_rujukan')->insert(['branch_id' => $cabang->id, 'legal_entity_id' => $cabang->legal_entity_id]);

    expect(fn () => ($this->simpan)($this->tujuan, $cabang))->toThrow(QueryException::class, 'uji_rujukan_foreign');
});
