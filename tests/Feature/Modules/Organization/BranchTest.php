<?php

use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membuat cabang yang aktif, dengan spasi di namanya dirapikan', function () {
    $badan = LegalEntity::factory()->create();
    $cabang = app(SaveBranch::class)->handle($badan, "\tCabang  Uji ", BranchTimeZone::Makassar)->fresh();

    expect([$cabang->legal_entity_id, $cabang->name, $cabang->time_zone, $cabang->is_active])
        ->toBe([$badan->id, 'Cabang Uji', BranchTimeZone::Makassar, true]);
});

it('menolak nama cabang yang sudah dipakai di badan hukum yang sama saja', function (string $nama) {
    [$badan, $badanLain] = LegalEntity::factory()->count(2)->create();
    $simpan = app(SaveBranch::class);
    $simpan->handle($badan, 'Uji Satu', BranchTimeZone::Jakarta);
    $pindahan = $simpan->handle($badanLain, $nama, BranchTimeZone::Jakarta);

    $pesan = 'Nama cabang ini sudah dipakai di badan hukum yang sama.';
    expect(fn () => $simpan->handle($badan, $nama, BranchTimeZone::Jayapura))->toThrow(NameRejected::class, $pesan)
        ->and(fn () => $simpan->handle($badan, $nama, BranchTimeZone::Jakarta, $pindahan))->toThrow(NameRejected::class, $pesan)
        ->and(Branch::query()->orderBy('id')->pluck('legal_entity_id')->all())->toBe([$badan->id, $badanLain->id]);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak nama cabang ganda yang ditulis langsung lewat SQL', function () {
    $cabang = Branch::factory()->create(['name' => 'Uji Satu']);
    $tulis = fn (array $baris) => AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->insert($baris));

    expect($tulis(Branch::factory()->for($cabang->legalEntity)->raw(['name' => 'UJI SATU'])))->toBe('branches_legal_entity_id_name_unique')
        ->and($tulis(Branch::factory()->raw(['name' => $cabang->name])))->toBeNull();
});

it('tidak menyebut pelanggaran unik lain sebagai nama cabang ganda', function () {
    $lama = Branch::factory()->create();
    $baru = (new Branch)->forceFill(['id' => $lama->id]);

    expect(fn () => app(SaveBranch::class)->handle($lama->legalEntity, 'Uji Lain', BranchTimeZone::Jakarta, $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'branches_pkey');
});

it('menolak nama cabang yang kosong', function (string $nama) {
    $badan = LegalEntity::factory()->create();

    expect(fn () => app(SaveBranch::class)->handle($badan, $nama, BranchTimeZone::Jakarta))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(Branch::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama cabang 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $badan = LegalEntity::factory()->create();
    $simpan = fn (string $nama) => app(SaveBranch::class)->handle($badan, $nama, BranchTimeZone::Jakarta);
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->insert(Branch::factory()->raw(['name' => $nama])));

    expect(fn () => $simpan($lebih))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('branches_name_check')
        ->and($tulis($pas))->toBeNull()
        ->and($simpan($pas)->fresh()->name)->toBe($pas);
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel cabang', function () {
    $baris = Branch::factory()->raw();

    expect(AlatUjiOrganisasi::bedaDenganCheck('branches', $baris, 'branches_name_check'))->toBe([])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->insert([...$baris, 'name' => ''])))->toBe('branches_name_check')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->insert([...$baris, 'name' => 'Uji  Satu'])))->toBe('branches_name_check');
});

it('hanya menerima zona waktu yang ada di enum, juga lewat SQL', function () {
    $baris = Branch::factory()->raw();
    $penolak = [];

    foreach ([...DateTimeZone::listIdentifiers(), 'asia/jakarta', 'WIB', '+07:00', ''] as $zona) {
        $penolak[$zona] = AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->insert([...$baris, 'name' => "Uji {$zona}.", 'time_zone' => $zona]));
    }

    $diterima = array_keys($penolak, null, true);
    expect($diterima)->toEqualCanonicalizing(array_column(BranchTimeZone::cases(), 'value'))
        ->and(array_values(array_unique(array_diff_key($penolak, array_flip($diterima)))))->toBe(['branches_time_zone_check']);
});

it('menolak badan hukum yang punya cabang dihapus lewat SQL', function () {
    $badan = Branch::factory()->create()->legalEntity;
    $tanpaCabang = LegalEntity::factory()->create();
    $hapus = fn (LegalEntity $b) => AlatUjiOrganisasi::penolak(fn () => DB::statement('DELETE FROM legal_entities WHERE id = ?', [$b->id]));

    expect($hapus($badan))->toBe('branches_legal_entity_id_foreign')
        ->and($hapus($tanpaCabang))->toBeNull()
        ->and(LegalEntity::query()->pluck('id')->all())->toBe([$badan->id]);
});

it('punya kunci unik gabungan untuk dirujuk tabel lain', function () {
    expect(collect(Schema::getIndexes('branches'))->firstWhere('name', 'branches_id_legal_entity_id_unique'))
        ->toMatchArray(['columns' => ['id', 'legal_entity_id'], 'unique' => true]);
});

it('mencatat nilai lama dan baru setiap kolom cabang di riwayat perubahan', function () {
    [$badan, $badanLain] = LegalEntity::factory()->count(2)->create();
    $cabang = app(SaveBranch::class)->handle($badan, 'Cabang Lama', BranchTimeZone::Jakarta);
    app(SaveBranch::class)->handle($badanLain, 'Cabang Baru', BranchTimeZone::Jayapura, $cabang);
    $cabang->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::riwayat($cabang))->toEqual([
        ['created', [], ['legal_entity_id' => $badan->id, 'name' => 'Cabang Lama', 'time_zone' => 'Asia/Jakarta', 'is_active' => true]],
        ['updated', ['legal_entity_id' => $badan->id, 'name' => 'Cabang Lama', 'time_zone' => 'Asia/Jakarta'],
            ['legal_entity_id' => $badanLain->id, 'name' => 'Cabang Baru', 'time_zone' => 'Asia/Jayapura']],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menolak semua aksi atas cabang lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(Branch::class))->toBe([]);
});

it('membuat lagi tabel cabang setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('branches'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('branches'))->toBeTrue();
});
