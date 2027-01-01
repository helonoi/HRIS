<?php

use App\Modules\Contracts\Models\EmploymentContract;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Kontrak hanya bisa diakhiri dan dibatalkan, masing-masing satu kali, juga lewat SQL langsung.
 */

/** SQLSTATE yang menolak perintah ini, atau null bila diterima. */
function sqlstateKontrak(Closure $perintah): ?string
{
    try {
        // Savepoint, supaya query sesudah penolakan tetap bisa berjalan di transaksi tes.
        DB::transaction(fn () => $perintah());
    } catch (QueryException $galat) {
        return (string) $galat->getCode();
    }

    return null;
}

/** @return Closure(array<string, mixed>): ?string Mengubah baris ini lewat SQL langsung. */
function pengubahKontrak(EmploymentContract $kontrak): Closure
{
    return fn (array $isi): ?string => sqlstateKontrak(fn () => DB::table('employment_contracts')->where('id', $kontrak->id)->update($isi));
}

it('menolak perubahan kolom lain, juga bersama pengakhiran atau pembatalan', function () {
    $kontrak = EmploymentContract::factory()->permanent()->create();
    $ubah = pengubahKontrak($kontrak);
    $lain = [
        'id' => 0, 'employee_id' => 0, 'legal_entity_id' => 0, 'type' => 'pkwt', 'starts_on' => '2027-01-02', 'ends_on' => '2027-12-31',
        'probation_ends_on' => '2027-03-31', 'recorder_id' => 0, 'created_at' => '2020-01-01 00:00:00+00',
    ];

    // Semua kolom, supaya kolom baru yang lupa dijaga membuat tes ini gagal.
    expect([...array_keys($lain), 'ended_on', 'voided_at'])->toEqualCanonicalizing(Schema::getColumnListing('employment_contracts'));

    foreach ($lain as $kolom => $nilai) {
        expect($kontrak->fresh()->getRawOriginal($kolom))->not->toBe($nilai, $kolom)
            ->and($ubah([$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and($ubah([$kolom => $nilai, 'ended_on' => '2027-06-30']))->toBe('P0001', $kolom)
            ->and($ubah([$kolom => $nilai, 'voided_at' => now()]))->toBe('P0001', $kolom);
    }
});

it('bisa diakhiri satu kali, lalu dibatalkan satu kali', function () {
    $ubah = pengubahKontrak(EmploymentContract::factory()->create());

    expect($ubah(['ended_on' => '2026-12-31']))->toBe('23514')
        ->and($ubah(['ended_on' => '2027-06-30']))->toBeNull()
        ->and($ubah(['ended_on' => '2027-07-31']))->toBe('P0001')
        ->and($ubah(['ended_on' => null]))->toBe('P0001')
        ->and($ubah(['voided_at' => '2027-07-01 00:00:00']))->toBeNull()
        ->and($ubah(['voided_at' => '2027-07-02 00:00:00']))->toBe('P0001')
        ->and($ubah(['voided_at' => null]))->toBe('P0001');
});

it('tidak bisa diakhiri setelah dibatalkan, atau sekaligus', function () {
    $ubah = pengubahKontrak(EmploymentContract::factory()->create());

    expect($ubah(['ended_on' => '2027-06-30', 'voided_at' => now()]))->toBe('P0001')
        ->and($ubah(['voided_at' => now()]))->toBeNull()
        ->and($ubah(['ended_on' => '2027-06-30']))->toBe('P0001');
});

it('tidak bisa dihapus, juga bila sudah dibatalkan', function (string $perintah) {
    EmploymentContract::factory()->create();
    EmploymentContract::factory()->voided()->create();

    expect(sqlstateKontrak(fn () => DB::statement($perintah)))->toBe('P0001')
        ->and(EmploymentContract::query()->count())->toBe(2);
})->with(['DELETE FROM employment_contracts', 'TRUNCATE employment_contracts', 'TRUNCATE employees CASCADE', 'TRUNCATE legal_entities CASCADE']);

it('melepas penjaganya saat migrasinya turun, dan memasangnya lagi saat naik', function () {
    $migrasi = require database_path('migrations/2027_01_01_000000_protect_employment_contracts.php');
    $hapus = fn (): ?string => sqlstateKontrak(fn () => DB::table('employment_contracts')->delete());
    $fungsi = fn (): bool => DB::table('pg_proc')->where('proname', 'employment_contracts_end_or_void_only')->exists();
    EmploymentContract::factory()->create();

    $migrasi->down();
    expect([$fungsi(), $hapus()])->toBe([false, null]);

    $migrasi->up();
    expect([$fungsi(), $hapus()])->toBe([true, 'P0001']);
});
