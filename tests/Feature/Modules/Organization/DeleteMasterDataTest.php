<?php

use App\Modules\Organization\Actions\DeleteMasterData;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('menghapus data induk yang belum pernah dipakai, dan mencatat isi terakhirnya', function (string $model, array $isi) {
    [$data, $lain] = $model::factory()->count(2)->create();
    // Diganti orang lain, supaya yang tercatat terbukti isi database, bukan isi model yang diterima.
    DB::table($data->getTable())->where('id', $data->id)->update(['name' => 'Uji Terakhir', ...$isi]);
    app(DeleteMasterData::class)->handle($data);

    [$kejadian, $lama, $baru] = AlatUjiOrganisasi::riwayat($data)[1];
    expect($model::query()->pluck('id')->all())->toBe([$lain->id])
        ->and([$kejadian, $baru])->toBe(['deleted', []])
        ->and($lama)->toMatchArray(['name' => 'Uji Terakhir', 'is_active' => true, ...$isi]);
})->with([
    [LegalEntity::class, []], [Branch::class, ['time_zone' => 'Asia/Jayapura']], [Department::class, []], [Position::class, []], [JobGrade::class, ['rank' => -5]],
]);

it('menghapus departemen dan jabatan bersama semua miliknya, dan mencatat setiap baris yang terhapus', function (string $model, array $milik) {
    // Keluar dari transaksi tes, karena syarat golongan jabatan baru diperiksa saat commit.
    DB::rollBack();
    [$data, $terhapus] = DB::transaction(function () use ($model, $milik) {
        [$data, $lain] = $model::factory()->count(2)->create();
        // Satu jabatan wajib punya golongan yang berlaku, dan golongan yang dibatalkan ikut terhapus.
        $isi = fn (string $kelas) => $kelas === PositionGrade::class ? ['effective_from' => '2026-01-01', 'voided_at' => now()] : ['is_active' => false];

        return [$data, collect($milik)->flatMap(function (string $kelas) use ($data, $lain, $isi) {
            $kelas::factory()->for($lain)->create();

            return [$kelas::factory()->for($data)->create(), $kelas::factory()->for($data)->create($isi($kelas))];
        })];
    });
    $jumlah = fn () => array_map(fn (string $kelas) => $kelas::query()->count(), [$model, ...$milik]);
    expect($jumlah())->toBe([2, ...array_fill(0, count($milik), 3)]);

    app(DeleteMasterData::class)->handle($data);

    expect($jumlah())->toBe([1, ...array_fill(0, count($milik), 1)])
        ->and(DB::table('audits')->where('event', 'deleted')->orderBy('id')->get(['auditable_type', 'auditable_id'])->map(fn ($a) => [$a->auditable_type, $a->auditable_id])->all())
        ->toBe($terhapus->push($data)->map(fn (Model $m) => [$m::class, $m->id])->all());
})->with([
    'departemen' => [Department::class, [LegalEntityDepartment::class]],
    'jabatan' => [Position::class, [LegalEntityPosition::class, PositionGrade::class]],
]);

it('menolak menghapus data yang masih dirujuk, dan tidak ada yang hilang atau tercatat', function (string $jenis, Closure $siapkan) {
    AlatUjiOrganisasi::buatTabelPenempatan();
    $data = $siapkan();
    $sebelum = AlatUjiOrganisasi::isiDataInduk();

    expect(fn () => app(DeleteMasterData::class)->handle($data))
        ->toThrow(MasterDataRejected::class, "{$jenis} ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.")
        ->and(AlatUjiOrganisasi::isiDataInduk())->toBe($sebelum);
})->with([
    'badan hukum dengan cabang' => ['Badan hukum', fn () => Branch::factory()->create(['is_active' => false])->legalEntity],
    'badan hukum dengan penanda departemen' => ['Badan hukum', fn () => LegalEntityDepartment::factory()->create(['is_active' => false])->legalEntity],
    'badan hukum dengan penanda jabatan' => ['Badan hukum', fn () => LegalEntityPosition::factory()->create(['is_active' => false])->legalEntity],
    'golongan di riwayat yang sudah dibatalkan' => ['Golongan', fn () => PositionGrade::factory()->create(['voided_at' => now()])->jobGrade],
    'cabang yang pernah dipakai' => ['Cabang', function () {
        $cabang = Branch::factory()->create();
        DB::table('uji_penempatan')->insert(['legal_entity_id' => $cabang->legal_entity_id, 'branch_id' => $cabang->id]);

        return $cabang;
    }],
    'departemen dengan satu dari dua penanda yang pernah dipakai' => ['Departemen', function () {
        $departemen = Department::factory()->create();
        [, $dipakai] = LegalEntityDepartment::factory()->count(2)->for($departemen)->create();
        DB::table('uji_penempatan')->insert(['legal_entity_id' => $dipakai->legal_entity_id, 'department_id' => $departemen->id]);

        return $departemen;
    }],
    'jabatan dengan satu dari dua penanda yang pernah dipakai' => ['Jabatan', function () {
        $jabatan = PositionGrade::factory()->create()->position;
        [, $dipakai] = LegalEntityPosition::factory()->count(2)->for($jabatan)->create();
        DB::table('uji_penempatan')->insert(['legal_entity_id' => $dipakai->legal_entity_id, 'position_id' => $jabatan->id]);

        return $jabatan;
    }],
]);

it('mengenali kedua jenis foreign key, juga bila baru ditolak sesudah penanda dan golongannya terhapus', function (string $model, string $aturan) {
    $data = $model::factory()->create();

    if ($data instanceof Position) {
        LegalEntityPosition::factory()->for($data)->create();
        PositionGrade::factory()->for($data)->create();
    }

    Schema::create('uji_rujukan', fn (Blueprint $table) => $table->foreignId('induk_id')->constrained($data->getTable())->onDelete($aturan));
    DB::table('uji_rujukan')->insert(['induk_id' => $data->id]);
    $sebelum = AlatUjiOrganisasi::isiDataInduk();

    expect(fn () => app(DeleteMasterData::class)->handle($data))->toThrow(MasterDataRejected::class, 'masih dirujuk data lain')
        ->and(AlatUjiOrganisasi::isiDataInduk())->toBe($sebelum);
})->with([LegalEntity::class, Branch::class, Department::class, Position::class, JobGrade::class])->with(['restrict', 'no action']);

it('tidak menyebut galat database lain sebagai data yang masih dirujuk', function () {
    Department::deleting(fn () => DB::select('select 1/0'));

    expect(fn () => app(DeleteMasterData::class)->handle(Department::factory()->create()))->toThrow(QueryException::class, '22012');
});
