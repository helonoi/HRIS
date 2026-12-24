<?php

use App\Modules\Organization\Actions\DeactivateDepartmentMark;
use App\Modules\Organization\Actions\MarkDepartment;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('menandai satu departemen di beberapa badan hukum, masing-masing satu kali', function () {
    [$badan, $badanLain] = LegalEntity::factory()->count(2)->create();
    [$departemen, $departemenLain] = Department::factory()->count(2)->create();
    $tandai = app(MarkDepartment::class);

    $penanda = $tandai->handle($badan, $departemen);
    $tandai->handle($badanLain, $departemen);
    $tandai->handle($badan, $departemenLain);
    $ulang = $tandai->handle($badan, $departemen);

    expect($ulang->id)->toBe($penanda->id)
        ->and(LegalEntityDepartment::query()->orderBy('id')->get(['legal_entity_id', 'department_id', 'is_active'])->toArray())->toBe([
            ['legal_entity_id' => $badan->id, 'department_id' => $departemen->id, 'is_active' => true],
            ['legal_entity_id' => $badanLain->id, 'department_id' => $departemen->id, 'is_active' => true],
            ['legal_entity_id' => $badan->id, 'department_id' => $departemenLain->id, 'is_active' => true],
        ])
        // Menandai lagi yang masih aktif tidak mengubah apa pun, jadi tidak tercatat.
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toHaveCount(1);
});

it('menolak penanda departemen ganda yang ditulis langsung lewat SQL, juga bila yang lama nonaktif', function (bool $aktif) {
    $lama = LegalEntityDepartment::factory()->create(['is_active' => $aktif]);
    $baru = ['legal_entity_id' => $lama->legal_entity_id, 'department_id' => $lama->department_id, 'is_active' => true];

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entity_departments')->insert($baru)))
        ->toBe('legal_entity_departments_legal_entity_id_department_id_unique');
})->with(['aktif' => true, 'nonaktif' => false]);

it('menonaktifkan penanda departemen di satu badan hukum saja', function () {
    $penanda = LegalEntityDepartment::factory()->create();
    $badanLain = LegalEntityDepartment::factory()->for($penanda->department)->create();
    $departemenLain = LegalEntityDepartment::factory()->for($penanda->legalEntity)->create();

    expect(app(DeactivateDepartmentMark::class)->handle($penanda)->is_active)->toBeFalse()
        ->and(LegalEntityDepartment::query()->pluck('is_active', 'id')->all())
        ->toEqual([$penanda->id => false, $badanLain->id => true, $departemenLain->id => true])
        ->and($penanda->department->fresh()->is_active)->toBeTrue();
});

it('mengaktifkan lagi penanda departemen di baris yang sama, dan mencatat setiap perubahannya', function () {
    [$badan, $departemen] = [LegalEntity::factory()->create(), Department::factory()->create()];
    $penanda = app(MarkDepartment::class)->handle($badan, $departemen);
    app(DeactivateDepartmentMark::class)->handle($penanda);
    $lagi = app(MarkDepartment::class)->handle($badan, $departemen);

    expect([$lagi->id, $lagi->is_active])->toBe([$penanda->id, true])
        ->and(LegalEntityDepartment::query()->sole()->is_active)->toBeTrue()
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toEqual([
            ['created', [], ['legal_entity_id' => $badan->id, 'department_id' => $departemen->id, 'is_active' => true]],
            ['updated', ['is_active' => true], ['is_active' => false]],
            ['updated', ['is_active' => false], ['is_active' => true]],
        ]);
});

it('memakai penanda departemen yang baru dibuat orang lain tepat sebelum disimpan', function () {
    [$badan, $departemen] = [LegalEntity::factory()->create(), Department::factory()->create()];
    // Meniru dua orang yang menandai bersamaan: barisnya belum ada saat Action mulai berjalan.
    LegalEntityDepartment::creating(fn () => DB::table('legal_entity_departments')
        ->insert(['legal_entity_id' => $badan->id, 'department_id' => $departemen->id, 'is_active' => false]));

    $penanda = app(MarkDepartment::class)->handle($badan, $departemen);

    expect(LegalEntityDepartment::query()->pluck('is_active', 'id')->all())->toBe([$penanda->id => true])
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toEqual([['updated', ['is_active' => false], ['is_active' => true]]]);
});

it('menonaktifkan menurut isi database, bukan menurut penanda departemen yang sudah lama dibaca', function () {
    $basi = LegalEntityDepartment::factory()->create(['is_active' => false]);
    app(MarkDepartment::class)->handle($basi->legalEntity, $basi->department);

    app(DeactivateDepartmentMark::class)->handle($basi);

    expect($basi->fresh()->is_active)->toBeFalse();
});

it('mengunci baris penanda departemen sebelum mengubahnya', function (Closure $ubah) {
    $penanda = LegalEntityDepartment::factory()->create();
    DB::enableQueryLog();
    $ubah($penanda);

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_ends_with($sql, 'for update')))->toHaveCount(1);
})->with([
    'menandai' => [fn (LegalEntityDepartment $p) => app(MarkDepartment::class)->handle($p->legalEntity, $p->department)],
    'menonaktifkan' => [fn (LegalEntityDepartment $p) => app(DeactivateDepartmentMark::class)->handle($p)],
]);

it('menolak badan hukum dan departemen yang punya penanda dihapus lewat SQL', function (string $tabel, string $kolom) {
    $penanda = LegalEntityDepartment::factory()->create(['is_active' => false]);
    $hapus = fn () => DB::table($tabel)->where('id', $penanda->getAttribute($kolom))->delete();

    expect(AlatUjiOrganisasi::penolak($hapus))->toBe("legal_entity_departments_{$kolom}_foreign");
})->with([['legal_entities', 'legal_entity_id'], ['departments', 'department_id']]);

it('punya kunci gabungan yang membatasi tabel lain ke departemen milik badan hukumnya', function () {
    // Meniru foreign key gabungan yang nanti dipakai tabel penempatan.
    Schema::create('uji_penempatan', function (Blueprint $table) {
        $table->bigInteger('legal_entity_id');
        $table->bigInteger('department_id');
        $table->foreign(['legal_entity_id', 'department_id'], 'uji_penempatan_foreign')
            ->references(['legal_entity_id', 'department_id'])->on('legal_entity_departments')->restrictOnDelete();
    });
    [$penanda, $lain] = LegalEntityDepartment::factory()->count(2)->create();
    $tempatkan = fn (int $badan, int $departemen) => AlatUjiOrganisasi::penolak(
        fn () => DB::table('uji_penempatan')->insert(['legal_entity_id' => $badan, 'department_id' => $departemen]));

    expect($tempatkan($penanda->legal_entity_id, $penanda->department_id))->toBeNull()
        ->and($tempatkan($penanda->legal_entity_id, $lain->department_id))->toBe('uji_penempatan_foreign')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entity_departments')->delete($penanda->id)))->toBe('uji_penempatan_foreign')
        ->and(app(DeactivateDepartmentMark::class)->handle($penanda)->is_active)->toBeFalse()
        ->and(DB::table('uji_penempatan')->count())->toBe(1);
});

it('menolak semua aksi atas penanda departemen lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(LegalEntityDepartment::class))->toBe([]);
});

it('membuat lagi tabel penanda departemen setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('legal_entity_departments'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('legal_entity_departments'))->toBeTrue();
});
