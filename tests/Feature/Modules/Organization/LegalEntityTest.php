<?php

use App\Modules\Organization\Actions\SaveLegalEntity;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membuat badan hukum yang aktif, dengan spasi di namanya dirapikan', function () {
    $badan = app(SaveLegalEntity::class)->handle("  Badan  Uji\u{00A0}\n")->fresh();

    expect([$badan->name, $badan->is_active])->toBe(['Badan Uji', true]);
});

it('menolak nama badan hukum yang sudah dipakai, saat menambah maupun mengubah', function (string $nama) {
    $simpan = app(SaveLegalEntity::class);
    $simpan->handle('Uji Satu');
    $lain = $simpan->handle('Uji Dua');

    expect(fn () => $simpan->handle($nama))->toThrow(NameRejected::class, 'Nama badan hukum ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nama, $lain))->toThrow(NameRejected::class, 'Nama badan hukum ini sudah dipakai.')
        ->and(LegalEntity::query()->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak nama badan hukum ganda yang ditulis langsung lewat SQL', function () {
    LegalEntity::factory()->create(['name' => 'Uji Satu']);

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entities')->insert(LegalEntity::factory()->raw(['name' => 'UJI SATU']))))
        ->toBe('legal_entities_name_unique');
});

it('menolak nama badan hukum yang baru dipakai orang lain tepat sebelum disimpan', function () {
    // Meniru dua orang yang menyimpan bersamaan: baris kembarnya belum ada saat Action mulai berjalan.
    LegalEntity::creating(fn () => DB::table('legal_entities')->insert(['name' => 'UJI SATU', 'is_active' => true]));

    expect(fn () => app(SaveLegalEntity::class)->handle('Uji Satu'))->toThrow(NameRejected::class, 'sudah dipakai');
});

it('mengizinkan mengganti huruf besar dan kecil pada nama badan hukum sendiri', function () {
    $badan = LegalEntity::factory()->create(['name' => 'uji satu']);

    expect(app(SaveLegalEntity::class)->handle('Uji Satu', $badan)->fresh()->name)->toBe('Uji Satu');
});

it('tidak menyebut pelanggaran unik lain sebagai nama badan hukum ganda', function () {
    $baru = (new LegalEntity)->forceFill(['id' => LegalEntity::factory()->create()->id]);

    expect(fn () => app(SaveLegalEntity::class)->handle('Uji Lain', $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'legal_entities_pkey');
});

it('menolak nama badan hukum yang kosong', function (string $nama) {
    expect(fn () => app(SaveLegalEntity::class)->handle($nama))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(LegalEntity::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama badan hukum 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entities')->insert(LegalEntity::factory()->raw(['name' => $nama])));

    expect(fn () => app(SaveLegalEntity::class)->handle($lebih))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('legal_entities_name_check')
        ->and($tulis($pas))->toBeNull()
        ->and(app(SaveLegalEntity::class)->handle($pas, LegalEntity::query()->sole())->fresh()->name)->toBe($pas);
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel badan hukum', function () {
    $baris = LegalEntity::factory()->raw();

    expect(AlatUjiOrganisasi::bedaDenganCheck('legal_entities', $baris, 'legal_entities_name_check'))->toBe([])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entities')->insert([...$baris, 'name' => ''])))->toBe('legal_entities_name_check')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('legal_entities')->insert([...$baris, 'name' => 'Uji  Satu'])))->toBe('legal_entities_name_check');
});

it('mencatat nilai lama dan baru setiap kolom badan hukum di riwayat perubahan', function () {
    $badan = app(SaveLegalEntity::class)->handle('Badan Lama');
    app(SaveLegalEntity::class)->handle('Badan Baru', $badan);
    $badan->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::riwayat($badan))->toEqual([
        ['created', [], ['name' => 'Badan Lama', 'is_active' => true]],
        ['updated', ['name' => 'Badan Lama'], ['name' => 'Badan Baru']],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menolak semua aksi atas badan hukum lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(LegalEntity::class))->toBe([]);
});

it('membuat lagi tabel badan hukum setelah migrasinya turun', function () {
    // Lewat artisan, bukan down() langsung, karena tabel yang merujuknya harus turun lebih dulu.
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('legal_entities'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('legal_entities'))->toBeTrue();
});
