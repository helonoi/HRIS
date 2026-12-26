<?php

use App\Modules\Organization\Actions\CreatePosition;
use App\Modules\Organization\Actions\SavePosition;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

function buatJabatanUji(string $nama): Position
{
    return app(CreatePosition::class)->handle($nama, JobGrade::factory()->create(), new DateTimeImmutable('2027-01-01'));
}

it('membuat jabatan yang aktif, dengan spasi di namanya dirapikan', function () {
    $jabatan = buatJabatanUji("  Jabatan  Uji\u{00A0}\n")->fresh();

    expect([$jabatan->name, $jabatan->is_active])->toBe(['Jabatan Uji', true]);
});

it('menolak nama jabatan yang sudah dipakai, saat menambah maupun mengubah', function (string $nama) {
    $simpan = app(SavePosition::class);
    buatJabatanUji('Uji Satu');
    $lain = buatJabatanUji('Uji Dua');

    expect(fn () => buatJabatanUji($nama))->toThrow(NameRejected::class, 'Nama jabatan ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nama, $lain))->toThrow(NameRejected::class, 'Nama jabatan ini sudah dipakai.')
        ->and(Position::query()->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak nama jabatan ganda yang ditulis langsung lewat SQL', function () {
    Position::factory()->create(['name' => 'Uji Satu']);

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('positions')->insert(Position::factory()->raw(['name' => 'UJI SATU']))))
        ->toBe('positions_name_unique');
});

it('menolak nama jabatan yang baru dipakai orang lain tepat sebelum disimpan', function () {
    // Meniru dua orang yang menyimpan bersamaan: baris kembarnya belum ada saat Action mulai berjalan.
    Position::creating(fn () => DB::table('positions')->insert(['name' => 'UJI SATU', 'is_active' => true]));

    expect(fn () => buatJabatanUji('Uji Satu'))->toThrow(NameRejected::class, 'sudah dipakai');
});

it('mengizinkan mengganti huruf besar dan kecil pada nama jabatan sendiri', function () {
    $jabatan = Position::factory()->create(['name' => 'uji satu']);

    expect(app(SavePosition::class)->handle('Uji Satu', $jabatan)->fresh()->name)->toBe('Uji Satu');
});

it('tidak menyebut pelanggaran unik lain sebagai nama jabatan ganda', function () {
    $baru = (new Position)->forceFill(['id' => Position::factory()->create()->id]);

    expect(fn () => app(SavePosition::class)->handle('Uji Lain', $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'positions_pkey');
});

it('menolak nama jabatan yang kosong', function (string $nama) {
    expect(fn () => buatJabatanUji($nama))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(Position::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama jabatan 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('positions')->insert(Position::factory()->raw(['name' => $nama])));

    expect(fn () => buatJabatanUji($lebih))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('positions_name_check')
        ->and($tulis($pas))->toBeNull()
        ->and(app(SavePosition::class)->handle($pas, Position::query()->sole())->fresh()->name)->toBe($pas);
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel jabatan', function () {
    $baris = Position::factory()->raw();

    expect(AlatUjiOrganisasi::bedaDenganCheck('positions', $baris, 'positions_name_check'))->toBe([])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('positions')->insert([...$baris, 'name' => ''])))->toBe('positions_name_check')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('positions')->insert([...$baris, 'name' => 'Uji  Satu'])))->toBe('positions_name_check');
});

it('mencatat nilai lama dan baru setiap kolom jabatan di riwayat perubahan', function () {
    $jabatan = buatJabatanUji('Jabatan Lama');
    app(SavePosition::class)->handle('Jabatan Baru', $jabatan);
    $jabatan->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::riwayat($jabatan))->toEqual([
        ['created', [], ['name' => 'Jabatan Lama', 'is_active' => true]],
        ['updated', ['name' => 'Jabatan Lama'], ['name' => 'Jabatan Baru']],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menolak semua aksi atas jabatan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(Position::class))->toBe([]);
});

it('membuat lagi tabel jabatan setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('positions'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('positions'))->toBeTrue();
});
