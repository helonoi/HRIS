<?php

use App\Modules\Organization\Actions\SaveJobGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\JobGrade;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membuat golongan yang aktif, dengan spasi di namanya dirapikan', function () {
    $golongan = app(SaveJobGrade::class)->handle("  Golongan  Uji\u{00A0}\n", 10)->fresh();

    expect([$golongan->name, $golongan->rank, $golongan->is_active])->toBe(['Golongan Uji', 10, true]);
});

it('menolak nama golongan yang sudah dipakai, saat menambah maupun mengubah', function (string $nama) {
    $simpan = app(SaveJobGrade::class);
    $simpan->handle('Uji Satu', 1);
    $lain = $simpan->handle('Uji Dua', 2);

    expect(fn () => $simpan->handle($nama, 3))->toThrow(NameRejected::class, 'Nama golongan ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nama, 2, $lain))->toThrow(NameRejected::class, 'Nama golongan ini sudah dipakai.')
        ->and(JobGrade::query()->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak urutan golongan yang sudah dipakai, saat menambah maupun mengubah', function () {
    $simpan = app(SaveJobGrade::class);
    $simpan->handle('Uji Satu', 1);
    $lain = $simpan->handle('Uji Dua', 2);

    expect(fn () => $simpan->handle('Uji Tiga', 1))->toThrow(GradeRejected::class, 'Urutan ini sudah dipakai golongan lain.')
        ->and(fn () => $simpan->handle('Uji Dua', 1, $lain))->toThrow(GradeRejected::class, 'Urutan ini sudah dipakai golongan lain.')
        ->and(JobGrade::query()->pluck('rank', 'name')->all())->toEqual(['Uji Satu' => 1, 'Uji Dua' => 2]);
});

it('menolak nama dan urutan golongan ganda yang ditulis langsung lewat SQL', function (array $ganti, string $constraint) {
    JobGrade::factory()->create(['name' => 'Uji Satu', 'rank' => 1]);

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('job_grades')->insert(['name' => 'Uji Dua', 'rank' => 2, 'is_active' => true, ...$ganti])))
        ->toBe($constraint);
})->with([
    'nama' => [['name' => 'UJI SATU'], 'job_grades_name_unique'],
    'urutan' => [['rank' => 1], 'job_grades_rank_unique'],
]);

it('menolak golongan yang baru dibuat orang lain tepat sebelum disimpan', function (string $nama, int $urutan, string $galat) {
    // Meniru dua orang yang menyimpan bersamaan: baris kembarnya belum ada saat Action mulai berjalan.
    JobGrade::creating(fn () => DB::table('job_grades')->insert(['name' => 'UJI SATU', 'rank' => 1, 'is_active' => true]));

    expect(fn () => app(SaveJobGrade::class)->handle($nama, $urutan))->toThrow($galat, 'sudah dipakai');
})->with([['Uji Satu', 2, NameRejected::class], ['Uji Dua', 1, GradeRejected::class]]);

it('tidak menyebut pelanggaran unik lain sebagai nama atau urutan golongan ganda', function () {
    $baru = (new JobGrade)->forceFill(['id' => JobGrade::factory()->create()->id]);

    expect(fn () => app(SaveJobGrade::class)->handle('Uji Lain', 0, $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'job_grades_pkey');
});

it('menolak nama golongan yang kosong', function (string $nama) {
    expect(fn () => app(SaveJobGrade::class)->handle($nama, 1))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(JobGrade::query()->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama golongan 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('job_grades')->insert(JobGrade::factory()->raw(['name' => $nama])));

    expect(fn () => app(SaveJobGrade::class)->handle($lebih, 1))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('job_grades_name_check')
        ->and($tulis($pas))->toBeNull()
        ->and(app(SaveJobGrade::class)->handle($pas, 1, JobGrade::query()->sole())->fresh()->name)->toBe($pas);
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel golongan', function () {
    // Urutannya null, supaya baris yang namanya diterima tidak bentrok di urutan yang sama.
    DB::statement('ALTER TABLE job_grades ALTER COLUMN rank DROP NOT NULL');
    $baris = ['rank' => null, 'is_active' => true];

    expect(AlatUjiOrganisasi::bedaDenganCheck('job_grades', $baris, 'job_grades_name_check'))->toBe([])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('job_grades')->insert([...$baris, 'name' => ''])))->toBe('job_grades_name_check')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('job_grades')->insert([...$baris, 'name' => 'Uji  Satu'])))->toBe('job_grades_name_check');
});

it('mencatat nilai lama dan baru setiap kolom golongan di riwayat perubahan', function () {
    $golongan = app(SaveJobGrade::class)->handle('Golongan Lama', 1);
    app(SaveJobGrade::class)->handle('Golongan Baru', 2, $golongan);
    $golongan->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::riwayat($golongan))->toEqual([
        ['created', [], ['name' => 'Golongan Lama', 'rank' => 1, 'is_active' => true]],
        ['updated', ['name' => 'Golongan Lama', 'rank' => 1], ['name' => 'Golongan Baru', 'rank' => 2]],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menolak semua aksi atas golongan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(JobGrade::class))->toBe([]);
});

it('membuat lagi tabel golongan setelah migrasinya turun', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('job_grades'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('job_grades'))->toBeTrue();
});
