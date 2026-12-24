<?php

use App\Modules\Organization\Actions\SaveDepartment;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Department;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membuat departemen yang aktif, dengan spasi di namanya dirapikan', function () {
    $departemen = app(SaveDepartment::class)->handle("  Departemen  Uji\u{00A0}\n")->fresh();

    expect([$departemen->name, $departemen->is_active])->toBe(['Departemen Uji', true]);
});

it('menolak nama departemen yang sudah dipakai, saat menambah maupun mengubah', function (string $nama) {
    $simpan = app(SaveDepartment::class);
    $simpan->handle('Uji Satu');
    $lain = $simpan->handle('Uji Dua');

    expect(fn () => $simpan->handle($nama))->toThrow(NameRejected::class, 'Nama departemen ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nama, $lain))->toThrow(NameRejected::class, 'Nama departemen ini sudah dipakai.')
        ->and(Department::query()->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak nama departemen ganda yang ditulis langsung lewat SQL', function () {
    Department::factory()->create(['name' => 'Uji Satu']);

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('departments')->insert(Department::factory()->raw(['name' => 'UJI SATU']))))
        ->toBe('departments_name_unique');
});

it('menolak nama departemen yang baru dipakai orang lain tepat sebelum disimpan', function () {
    // Meniru dua orang yang menyimpan bersamaan: baris kembarnya belum ada saat Action mulai berjalan.
    Department::creating(fn () => DB::table('departments')->insert(['name' => 'UJI SATU', 'is_active' => true]));

    expect(fn () => app(SaveDepartment::class)->handle('Uji Satu'))->toThrow(NameRejected::class, 'sudah dipakai');
});

it('mengizinkan mengganti huruf besar dan kecil pada nama departemen sendiri', function () {
    $departemen = Department::factory()->create(['name' => 'uji satu']);

    expect(app(SaveDepartment::class)->handle('Uji Satu', $departemen)->fresh()->name)->toBe('Uji Satu');
});

it('tidak menyebut pelanggaran unik lain sebagai nama departemen ganda', function () {
    $baru = (new Department)->forceFill(['id' => Department::factory()->create()->id]);

    expect(fn () => app(SaveDepartment::class)->handle('Uji Lain', $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'departments_pkey');
});

it('menolak nama departemen yang kosong', function (string $nama) {
    expect(fn () => app(SaveDepartment::class)->handle($nama))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(Department::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama departemen 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('departments')->insert(Department::factory()->raw(['name' => $nama])));

    expect(fn () => app(SaveDepartment::class)->handle($lebih))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('departments_name_check')
        ->and($tulis($pas))->toBeNull()
        ->and(app(SaveDepartment::class)->handle($pas, Department::query()->sole())->fresh()->name)->toBe($pas);
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel departemen', function () {
    $baris = Department::factory()->raw();

    expect(AlatUjiOrganisasi::bedaDenganCheck('departments', $baris, 'departments_name_check'))->toBe([])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('departments')->insert([...$baris, 'name' => ''])))->toBe('departments_name_check')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('departments')->insert([...$baris, 'name' => 'Uji  Satu'])))->toBe('departments_name_check');
});

it('mencatat nilai lama dan baru setiap kolom departemen di riwayat perubahan', function () {
    $departemen = app(SaveDepartment::class)->handle('Departemen Lama');
    app(SaveDepartment::class)->handle('Departemen Baru', $departemen);
    $departemen->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::riwayat($departemen))->toEqual([
        ['created', [], ['name' => 'Departemen Lama', 'is_active' => true]],
        ['updated', ['name' => 'Departemen Lama'], ['name' => 'Departemen Baru']],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menolak semua aksi atas departemen lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(Department::class))->toBe([]);
});

it('membuat lagi tabel departemen setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('departments'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('departments'))->toBeTrue();
});
