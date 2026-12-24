<?php

use App\Modules\Organization\Actions\DeactivatePositionMark;
use App\Modules\Organization\Actions\MarkPosition;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('menandai satu jabatan di beberapa badan hukum, masing-masing satu kali', function () {
    [$badan, $badanLain] = LegalEntity::factory()->count(2)->create();
    [$jabatan, $jabatanLain] = Position::factory()->count(2)->create();
    $tandai = app(MarkPosition::class);

    $penanda = $tandai->handle($badan, $jabatan);
    $tandai->handle($badanLain, $jabatan);
    $tandai->handle($badan, $jabatanLain);
    $ulang = $tandai->handle($badan, $jabatan);

    expect($ulang->id)->toBe($penanda->id)
        ->and(LegalEntityPosition::query()->orderBy('id')->get(['legal_entity_id', 'position_id', 'is_active'])->toArray())->toBe([
            ['legal_entity_id' => $badan->id, 'position_id' => $jabatan->id, 'is_active' => true],
            ['legal_entity_id' => $badanLain->id, 'position_id' => $jabatan->id, 'is_active' => true],
            ['legal_entity_id' => $badan->id, 'position_id' => $jabatanLain->id, 'is_active' => true],
        ])
        // Menandai lagi yang masih aktif tidak mengubah apa pun, jadi tidak tercatat.
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toHaveCount(1);
});

it('menolak penanda jabatan ganda yang ditulis langsung lewat SQL, juga bila yang lama nonaktif', function (bool $aktif) {
    $lama = LegalEntityPosition::factory()->create(['is_active' => $aktif]);
    $baru = ['legal_entity_id' => $lama->legal_entity_id, 'position_id' => $lama->position_id, 'is_active' => true];

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entity_positions')->insert($baru)))
        ->toBe('legal_entity_positions_legal_entity_id_position_id_unique');
})->with(['aktif' => true, 'nonaktif' => false]);

it('menonaktifkan penanda jabatan di satu badan hukum saja', function () {
    $penanda = LegalEntityPosition::factory()->create();
    $badanLain = LegalEntityPosition::factory()->for($penanda->position)->create();
    $jabatanLain = LegalEntityPosition::factory()->for($penanda->legalEntity)->create();

    expect(app(DeactivatePositionMark::class)->handle($penanda)->is_active)->toBeFalse()
        ->and(LegalEntityPosition::query()->pluck('is_active', 'id')->all())
        ->toEqual([$penanda->id => false, $badanLain->id => true, $jabatanLain->id => true])
        ->and($penanda->position->fresh()->is_active)->toBeTrue();
});

it('mengaktifkan lagi penanda jabatan di baris yang sama, dan mencatat setiap perubahannya', function () {
    [$badan, $jabatan] = [LegalEntity::factory()->create(), Position::factory()->create()];
    $penanda = app(MarkPosition::class)->handle($badan, $jabatan);
    app(DeactivatePositionMark::class)->handle($penanda);
    $lagi = app(MarkPosition::class)->handle($badan, $jabatan);

    expect([$lagi->id, $lagi->is_active])->toBe([$penanda->id, true])
        ->and(LegalEntityPosition::query()->sole()->is_active)->toBeTrue()
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toEqual([
            ['created', [], ['legal_entity_id' => $badan->id, 'position_id' => $jabatan->id, 'is_active' => true]],
            ['updated', ['is_active' => true], ['is_active' => false]],
            ['updated', ['is_active' => false], ['is_active' => true]],
        ]);
});

it('memakai penanda jabatan yang baru dibuat orang lain tepat sebelum disimpan', function () {
    [$badan, $jabatan] = [LegalEntity::factory()->create(), Position::factory()->create()];
    // Meniru dua orang yang menandai bersamaan: barisnya belum ada saat Action mulai berjalan.
    LegalEntityPosition::creating(fn () => DB::table('legal_entity_positions')
        ->insert(['legal_entity_id' => $badan->id, 'position_id' => $jabatan->id, 'is_active' => false]));

    $penanda = app(MarkPosition::class)->handle($badan, $jabatan);

    expect(LegalEntityPosition::query()->pluck('is_active', 'id')->all())->toBe([$penanda->id => true])
        ->and(AlatUjiOrganisasi::riwayat($penanda))->toEqual([['updated', ['is_active' => false], ['is_active' => true]]]);
});

it('menonaktifkan menurut isi database, bukan menurut penanda jabatan yang sudah lama dibaca', function () {
    $basi = LegalEntityPosition::factory()->create(['is_active' => false]);
    app(MarkPosition::class)->handle($basi->legalEntity, $basi->position);

    app(DeactivatePositionMark::class)->handle($basi);

    expect($basi->fresh()->is_active)->toBeFalse();
});

it('mengunci baris penanda jabatan sebelum mengubahnya', function (Closure $ubah) {
    $penanda = LegalEntityPosition::factory()->create();
    DB::enableQueryLog();
    $ubah($penanda);

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_ends_with($sql, 'for update')))->toHaveCount(1);
})->with([
    'menandai' => [fn (LegalEntityPosition $p) => app(MarkPosition::class)->handle($p->legalEntity, $p->position)],
    'menonaktifkan' => [fn (LegalEntityPosition $p) => app(DeactivatePositionMark::class)->handle($p)],
]);

it('menolak badan hukum dan jabatan yang punya penanda dihapus lewat SQL', function (string $tabel, string $kolom) {
    $penanda = LegalEntityPosition::factory()->create(['is_active' => false]);
    $hapus = fn () => DB::table($tabel)->where('id', $penanda->getAttribute($kolom))->delete();

    expect(AlatUjiOrganisasi::penolak($hapus))->toBe("legal_entity_positions_{$kolom}_foreign");
})->with([['legal_entities', 'legal_entity_id'], ['positions', 'position_id']]);

it('punya kunci gabungan yang membatasi tabel lain ke jabatan milik badan hukumnya', function () {
    // Meniru foreign key gabungan yang nanti dipakai tabel penempatan.
    Schema::create('uji_penempatan', function (Blueprint $table) {
        $table->bigInteger('legal_entity_id');
        $table->bigInteger('position_id');
        $table->foreign(['legal_entity_id', 'position_id'], 'uji_penempatan_foreign')
            ->references(['legal_entity_id', 'position_id'])->on('legal_entity_positions')->restrictOnDelete();
    });
    [$penanda, $lain] = LegalEntityPosition::factory()->count(2)->create();
    $tempatkan = fn (int $badan, int $jabatan) => AlatUjiOrganisasi::penolak(
        fn () => DB::table('uji_penempatan')->insert(['legal_entity_id' => $badan, 'position_id' => $jabatan]));

    expect($tempatkan($penanda->legal_entity_id, $penanda->position_id))->toBeNull()
        ->and($tempatkan($penanda->legal_entity_id, $lain->position_id))->toBe('uji_penempatan_foreign')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entity_positions')->delete($penanda->id)))->toBe('uji_penempatan_foreign')
        ->and(app(DeactivatePositionMark::class)->handle($penanda)->is_active)->toBeFalse()
        ->and(DB::table('uji_penempatan')->count())->toBe(1);
});

it('menolak semua aksi atas penanda jabatan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(LegalEntityPosition::class))->toBe([]);
});

it('membuat lagi tabel penanda jabatan setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('legal_entity_positions'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('legal_entity_positions'))->toBeTrue();
});
