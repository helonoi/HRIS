<?php

use App\Models\User;
use App\Modules\Core\Models\RetentionPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

it('menolak isi yang salah di database', function (array $isi, string $constraint) {
    expect(fn () => DB::transaction(fn () => RetentionPeriod::factory()->create($isi)))
        ->toThrow(fn (QueryException $galat) => expect($galat->getCode())->toBe('23514')
            ->and($galat->getMessage())->toContain("\"{$constraint}\""));
})->with([
    'lama nol' => [['months' => 0], 'retention_periods_months_check'],
    'lama negatif' => [['months' => -1], 'retention_periods_months_check'],
    'pencatat nol' => [['recorder_id' => 0], 'retention_periods_recorder_id_check'],
    // Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
    'pencatat sepanjang NIK' => [['recorder_id' => 9971010101010001], 'retention_periods_recorder_id_check'],
]);

it('menolak perubahan lewat SQL, juga bila tidak ada baris yang kena', function (string $sql) {
    RetentionPeriod::factory()->create(['months' => 3]);

    // P0001 berasal dari trigger, bukan dari CHECK.
    expect(fn () => DB::transaction(fn () => DB::statement($sql)))
        ->toThrow(fn (QueryException $galat) => expect($galat->getCode())->toBe('P0001'))
        ->and(RetentionPeriod::query()->sole()->months)->toBe(3);
})->with([
    'UPDATE retention_periods SET months = 4', 'UPDATE retention_periods SET months = 4 WHERE false',
    'DELETE FROM retention_periods', 'DELETE FROM retention_periods WHERE false', 'TRUNCATE retention_periods',
]);

it('menolak perubahan lewat model, juga tanpa event', function (Closure $ubah) {
    $baris = RetentionPeriod::factory()->create(['months' => 3]);

    expect(fn () => $ubah($baris))->toThrow(LogicException::class, 'Masa simpan tidak bisa diubah atau dihapus');
})->with([
    'saveQuietly' => [fn (RetentionPeriod $baris) => $baris->forceFill(['months' => 4])->saveQuietly()],
    'delete' => [fn (RetentionPeriod $baris) => $baris->delete()],
]);

it('menolak semua aksi lewat policy, dengan method biasa', function (string $aksi) {
    $pengguna = User::factory()->create();

    expect(method_exists(Gate::getPolicyFor(RetentionPeriod::class), $aksi))->toBeTrue()
        ->and(Gate::forUser($pengguna)->allows($aksi, RetentionPeriod::class))->toBeFalse()
        ->and(Gate::forUser($pengguna)->allows($aksi, new RetentionPeriod))->toBeFalse();
})->with(['viewAny', 'view', 'create', 'update', 'delete']);

it('naik lagi setelah turun, tanpa sisa trigger dan fungsi', function () {
    $migrasi = require database_path('migrations/2026_12_31_000300_create_retention_periods_table.php');
    $sisa = fn (): array => [
        Schema::hasTable('retention_periods'),
        DB::table('pg_trigger')->where('tgname', 'retention_periods_append_only')->count(),
        DB::table('pg_proc')->where('proname', 'retention_periods_append_only')->count(),
    ];

    expect($sisa())->toBe([true, 1, 1]);
    $migrasi->down();
    expect($sisa())->toBe([false, 0, 0]);
    $migrasi->up();
    expect($sisa())->toBe([true, 1, 1]);
});
