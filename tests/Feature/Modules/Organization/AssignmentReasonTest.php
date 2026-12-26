<?php

use App\Modules\Organization\Actions\DeleteAssignmentReason;
use App\Modules\Organization\Actions\SaveAssignmentReason;
use App\Modules\Organization\Actions\SwitchAssignmentReason;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentReasonRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\AssignmentReason;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

const ALASAN_BAWAAN = [
    'initial_placement' => 'Penempatan awal', 'promotion' => 'Promosi', 'demotion' => 'Demosi', 'transfer' => 'Mutasi',
    'legal_entity_change' => 'Pindah badan hukum', 'temporary_assignment' => 'Penugasan sementara',
    'temporary_assignment_end' => 'Selesai penugasan sementara', 'reorganization' => 'Reorganisasi',
    'manager_change' => 'Ganti atasan', 'data_correction' => 'Koreksi data',
];

const ALASAN_DIPAKAI_SISTEM = ['initial_placement', 'temporary_assignment', 'temporary_assignment_end', 'data_correction'];

it('punya sepuluh alasan bawaan tepat satu kali, juga setelah migrasinya turun lalu naik', function () {
    $isi = fn (): array => DB::table('assignment_reasons')->orderBy('id')->get(['code', 'name', 'is_active'])->map(fn (stdClass $a): array => (array) $a)->all();
    $harapan = array_map(fn (string $kode, string $nama): array => ['code' => $kode, 'name' => $nama, 'is_active' => true],
        array_keys(ALASAN_BAWAAN), ALASAN_BAWAAN);

    expect($isi())->toBe($harapan)
        ->and(array_column(AssignmentReasonCode::cases(), 'value'))->toBe(array_keys(ALASAN_BAWAAN))
        ->and(AssignmentReason::query()->where('code', AssignmentReasonCode::Promotion)->sole()->code)->toBe(AssignmentReasonCode::Promotion);

    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('assignment_reasons'))->toBeFalse()
        ->and(DB::scalar("select count(*) from pg_proc where proname = 'assignment_reasons_keep_builtin'"))->toBe(0);

    $this->artisan('migrate')->assertSuccessful();
    expect($isi())->toBe($harapan);
});

it('tidak punya kolom keterangan bebas', function () {
    expect(Schema::getColumnListing('assignment_reasons'))->toEqualCanonicalizing(['id', 'name', 'code', 'is_active', 'created_at', 'updated_at']);
});

it('menambah alasan yang aktif dan tanpa kode, dengan spasi di namanya dirapikan', function () {
    $alasan = app(SaveAssignmentReason::class)->handle("  Alasan  Uji\u{00A0}\n")->fresh();

    expect([$alasan->name, $alasan->code, $alasan->is_active])->toBe(['Alasan Uji', null, true]);
});

it('menolak nama alasan yang sudah dipakai, saat menambah maupun mengubah', function (string $nama) {
    $simpan = app(SaveAssignmentReason::class);
    $simpan->handle('Uji Satu');
    $lain = $simpan->handle('Uji Dua');

    expect(fn () => $simpan->handle($nama))->toThrow(NameRejected::class, 'Nama alasan ini sudah dipakai.')
        ->and(fn () => $simpan->handle($nama, $lain))->toThrow(NameRejected::class, 'Nama alasan ini sudah dipakai.')
        ->and(AssignmentReason::query()->whereNull('code')->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', 'Uji Dua']);
})->with(AlatUjiOrganisasi::NAMA_KEMBAR);

it('menolak nama alasan bawaan dipakai lagi, lewat Action maupun SQL', function () {
    expect(fn () => app(SaveAssignmentReason::class)->handle(' PENEMPATAN  awal'))->toThrow(NameRejected::class, 'Nama alasan ini sudah dipakai.')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->insert(['name' => 'PROMOSI', 'is_active' => true])))
        ->toBe('assignment_reasons_name_unique');
});

it('menolak nama alasan yang baru dipakai orang lain tepat sebelum disimpan', function () {
    // Meniru dua orang yang menyimpan bersamaan: baris kembarnya belum ada saat Action mulai berjalan.
    AssignmentReason::creating(fn () => DB::table('assignment_reasons')->insert(['name' => 'UJI SATU', 'is_active' => true]));

    expect(fn () => app(SaveAssignmentReason::class)->handle('Uji Satu'))->toThrow(NameRejected::class, 'sudah dipakai');
});

it('mengizinkan mengganti huruf besar dan kecil pada nama alasan sendiri', function () {
    $alasan = AssignmentReason::factory()->create(['name' => 'uji satu']);

    expect(app(SaveAssignmentReason::class)->handle('Uji Satu', $alasan)->fresh()->name)->toBe('Uji Satu');
});

it('tidak menyebut pelanggaran unik lain sebagai nama alasan ganda', function () {
    $baru = (new AssignmentReason)->forceFill(['id' => AssignmentReason::factory()->create()->id]);

    expect(fn () => app(SaveAssignmentReason::class)->handle('Uji Lain', $baru))
        ->toThrow(UniqueConstraintViolationException::class, 'assignment_reasons_pkey');
});

it('menolak nama alasan yang kosong', function (string $nama) {
    expect(fn () => app(SaveAssignmentReason::class)->handle($nama))->toThrow(NameRejected::class, 'Nama tidak boleh kosong.')
        ->and(AssignmentReason::query()->whereNull('code')->count())->toBe(0);
})->with(AlatUjiOrganisasi::NAMA_KOSONG);

it('membatasi nama alasan 150 karakter, juga lewat SQL', function () {
    // Dua byte per karakter, supaya hitungan per byte ketahuan.
    [$pas, $lebih] = [str_repeat('é', 150), str_repeat('é', 151)];
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->insert(['name' => $nama, 'is_active' => true]));

    expect(fn () => app(SaveAssignmentReason::class)->handle($lebih))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.')
        ->and($tulis($lebih))->toBe('assignment_reasons_name_check')
        ->and($tulis($pas))->toBeNull();
});

it('merapikan karakter yang sama persis dengan yang ditolak CHECK di tabel alasan', function () {
    $baris = AssignmentReason::factory()->raw();
    $tulis = fn (string $nama) => AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->insert([...$baris, 'name' => $nama]));

    expect(AlatUjiOrganisasi::bedaDenganCheck('assignment_reasons', $baris, 'assignment_reasons_name_check'))->toBe([])
        ->and($tulis(''))->toBe('assignment_reasons_name_check')
        ->and($tulis('Uji  Satu'))->toBe('assignment_reasons_name_check');
});

it('menolak alasan buatan HR diberi kode lewat SQL', function (string $kode, string $penolak) {
    $alasan = AssignmentReason::factory()->create();

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->where('id', $alasan->id)->update(['code' => $kode])))->toBe($penolak)
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->insert(AssignmentReason::factory()->raw(['code' => $kode]))))->toBe($penolak);
})->with([
    'kode baru' => ['kode_fiktif', 'assignment_reasons_code_check'],
    'kode bawaan' => ['promotion', 'assignment_reasons_code_unique'],
]);

it('menolak alasan bawaan diganti nama dan kodenya, atau dihapus lewat SQL', function (string $kode) {
    $alasan = AssignmentReason::query()->where('code', $kode)->sole();
    $baris = fn () => DB::table('assignment_reasons')->where('code', $kode);

    expect(fn () => app(SaveAssignmentReason::class)->handle('Uji Satu', $alasan))->toThrow(NameRejected::class, 'Nama alasan bawaan tidak bisa diubah.')
        ->and(AlatUjiOrganisasi::penolak(fn () => $baris()->delete()))->toContain('SQLSTATE[23001]')
        ->and(AlatUjiOrganisasi::penolak(fn () => $baris()->update(['name' => 'Uji Satu'])))->toContain('SQLSTATE[23001]')
        ->and(AlatUjiOrganisasi::penolak(fn () => $baris()->update(['code' => null])))->toContain('SQLSTATE[23001]')
        ->and($baris()->sole()->name)->toBe(ALASAN_BAWAAN[$kode]);
})->with(array_keys(ALASAN_BAWAAN));

it('menolak tabel alasan dikosongkan sekaligus', function () {
    // CASCADE, karena tanpa itu PostgreSQL sudah menolak tabel yang dirujuk tabel lain sebelum triggernya berjalan.
    expect(AlatUjiOrganisasi::penolak(fn () => DB::statement('TRUNCATE assignment_reasons CASCADE')))->toContain('SQLSTATE[23001]')
        ->and(AssignmentReason::query()->count())->toBe(10);
});

it('menolak alasan yang dipakai sistem dinonaktifkan lewat SQL', function (string $kode) {
    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->where('code', $kode)->update(['is_active' => false])))
        ->toBe('assignment_reasons_is_active_check')
        ->and(AssignmentReason::query()->where('code', $kode)->sole()->is_active)->toBeTrue();
})->with(ALASAN_DIPAKAI_SISTEM);

it('menolak lewat Action alasan bawaan dihapus', function (string $kode) {
    $alasan = AssignmentReason::query()->where('code', $kode)->sole();

    expect(fn () => app(DeleteAssignmentReason::class)->handle($alasan))->toThrow(AssignmentReasonRejected::class, 'Alasan bawaan tidak bisa dihapus.')
        ->and(AssignmentReason::query()->count())->toBe(10);
})->with(array_keys(ALASAN_BAWAAN));

it('menolak lewat Action alasan yang dipakai sistem dinonaktifkan', function (string $kode) {
    $alasan = AssignmentReason::query()->where('code', $kode)->sole();

    expect(fn () => app(SwitchAssignmentReason::class)->handle($alasan, false))
        ->toThrow(AssignmentReasonRejected::class, 'Alasan ini dipakai sistem, jadi tidak bisa dinonaktifkan.')
        ->and($alasan->fresh()->is_active)->toBeTrue();
})->with(ALASAN_DIPAKAI_SISTEM);

it('menonaktifkan lalu mengaktifkan lagi alasan bawaan lainnya', function (string $kode) {
    $alasan = AssignmentReason::query()->where('code', $kode)->sole();
    $ubah = app(SwitchAssignmentReason::class);

    expect($ubah->handle($alasan, false)->fresh()->is_active)->toBeFalse()
        // Model yang dikirim sudah basi: isinya masih aktif.
        ->and($ubah->handle($alasan, true)->fresh()->is_active)->toBeTrue();
})->with(array_values(array_diff(array_keys(ALASAN_BAWAAN), ALASAN_DIPAKAI_SISTEM)));

it('menghapus alasan yang belum pernah dipakai, dan hanya yang itu', function () {
    [$alasan, $lain] = AssignmentReason::factory()->count(2)->create();
    app(DeleteAssignmentReason::class)->handle($alasan);

    expect(AssignmentReason::query()->whereNull('code')->pluck('id')->all())->toBe([$lain->id])
        // Yang sudah dihapus orang lain tidak dihapus dan dicatat dua kali.
        ->and(fn () => app(DeleteAssignmentReason::class)->handle($alasan))->toThrow(ModelNotFoundException::class);
});

it('menolak alasan yang sudah pernah dipakai dihapus, tetapi bisa dinonaktifkan', function (string $aturan) {
    // Meniru foreign key yang nanti dipakai tabel penempatan.
    Schema::create('uji_penempatan_alasan', function (Blueprint $table) use ($aturan) {
        $table->foreignId('reason_id')->constrained('assignment_reasons', indexName: 'uji_penempatan_alasan_foreign')->onDelete($aturan);
    });
    $alasan = AssignmentReason::factory()->create();
    DB::table('uji_penempatan_alasan')->insert(['reason_id' => $alasan->id]);

    expect(fn () => app(DeleteAssignmentReason::class)->handle($alasan))
        ->toThrow(AssignmentReasonRejected::class, 'Alasan ini sudah pernah dipakai, jadi hanya bisa dinonaktifkan.')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('assignment_reasons')->delete($alasan->id)))->toBe('uji_penempatan_alasan_foreign')
        ->and(app(SwitchAssignmentReason::class)->handle($alasan, false)->fresh()->is_active)->toBeFalse()
        ->and(DB::table('uji_penempatan_alasan')->count())->toBe(1);
})->with(['restrict', 'no action']);

it('mengunci baris alasan sebelum mengubah atau menghapusnya', function (Closure $ubah) {
    $alasan = AssignmentReason::factory()->create();
    DB::enableQueryLog();
    $ubah($alasan);

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_ends_with($sql, 'for update')))->toHaveCount(1);
})->with([
    'menonaktifkan' => [fn (AssignmentReason $a) => app(SwitchAssignmentReason::class)->handle($a, false)],
    'menghapus' => [fn (AssignmentReason $a) => app(DeleteAssignmentReason::class)->handle($a)],
]);

it('mencatat setiap perubahan alasan di riwayat perubahan', function () {
    $alasan = app(SaveAssignmentReason::class)->handle('Alasan Lama');
    app(SaveAssignmentReason::class)->handle('Alasan Baru', $alasan);
    app(SwitchAssignmentReason::class)->handle($alasan, false);
    app(DeleteAssignmentReason::class)->handle($alasan);

    expect(AlatUjiOrganisasi::riwayat($alasan))->toEqual([
        ['created', [], ['name' => 'Alasan Lama', 'is_active' => true]],
        ['updated', ['name' => 'Alasan Lama'], ['name' => 'Alasan Baru']],
        ['updated', ['is_active' => true], ['is_active' => false]],
        ['deleted', ['name' => 'Alasan Baru', 'code' => null, 'is_active' => false], []],
    ]);
});

it('menolak semua aksi atas alasan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(AssignmentReason::class))->toBe([]);
});
