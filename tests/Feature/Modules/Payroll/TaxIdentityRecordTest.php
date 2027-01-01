<?php

use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** SQLSTATE yang menolak perintah ini, atau null bila diterima. */
function sqlstateIdentitasPajak(Closure $perintah): ?string
{
    try {
        DB::transaction(fn () => $perintah());
    } catch (QueryException $galat) {
        return (string) $galat->getCode();
    }

    return null;
}

/** Nama constraint yang menolak satu baris dengan isi ini, atau null bila diterima. */
function penolakIdentitasPajak(array $isi): ?string
{
    $baris = [...TaxIdentityRecord::factory()->raw(), 'created_at' => now(), ...$isi];

    return AlatUjiOrganisasi::penolak(fn () => DB::table('tax_identity_records')->insert($baris));
}

it('menerima semua status di database, kecuali belum diperiksa dan status yang tidak dikenal', function () {
    foreach (TaxIdentityStatus::cases() as $status) {
        expect(penolakIdentitasPajak(['status' => $status->value]))
            ->toBe($status === TaxIdentityStatus::Unchecked ? 'tax_identity_records_status_check' : null, $status->value);
    }

    expect(penolakIdentitasPajak(['status' => 'lain']))->toBe('tax_identity_records_status_check');
});

it('menolak id pencatat yang bisa memuat NIK', function (int $pencatat, ?string $penolak) {
    expect(penolakIdentitasPajak(['recorder_id' => $pencatat]))->toBe($penolak);
})->with([
    [0, 'tax_identity_records_recorder_id_check'], [1, null], [999_999_999_999, null],
    [1_000_000_000_000, 'tax_identity_records_recorder_id_check'], [9971064506900051, 'tax_identity_records_recorder_id_check'],
]);

it('menolak tanggal periksa sesudah hari pencatatannya di WIT, juga lewat SQL', function (string $dicatat, string $diperiksa, ?string $penolak) {
    expect(penolakIdentitasPajak(['created_at' => $dicatat, 'checked_on' => $diperiksa]))->toBe($penolak);
})->with([
    'hari yang sama' => ['2027-03-14 14:59:59+00', '2027-03-14', null],
    'besok' => ['2027-03-14 14:59:59+00', '2027-03-15', 'tax_identity_records_checked_on_check'],
    'WIT sudah berganti hari' => ['2027-03-14 15:00:00+00', '2027-03-15', null],
    'lusa' => ['2027-03-14 15:00:00+00', '2027-03-16', 'tax_identity_records_checked_on_check'],
]);

it('menolak setiap perubahan pada catatan selain membatalkannya satu kali', function () {
    $catatan = TaxIdentityRecord::factory()->create();
    $ubah = fn (array $isi) => sqlstateIdentitasPajak(fn () => DB::table('tax_identity_records')->where('id', $catatan->id)->update($isi));
    $lain = [
        'id' => 0, 'employee_id' => 0, 'effective_from' => '2027-01-02', 'status' => 'own_npwp', 'checked_on' => '2026-01-01',
        'recorder_id' => 0, 'created_at' => '2027-01-01 00:00:00+00',
    ];

    // Semua kolom, supaya kolom baru yang lupa dijaga membuat tes ini gagal.
    expect([...array_keys($lain), 'voided_at'])->toEqualCanonicalizing(Schema::getColumnListing('tax_identity_records'));

    foreach ($lain as $kolom => $nilai) {
        expect($catatan->fresh()->getRawOriginal($kolom))->not->toBe($nilai, $kolom)
            ->and($ubah([$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and($ubah([$kolom => $nilai, 'voided_at' => now()]))->toBe('P0001', $kolom);
    }

    // Perintah yang tidak mengubah apa pun juga ditolak.
    expect($ubah(['voided_at' => null]))->toBe('P0001')
        ->and($ubah(['voided_at' => now()]))->toBeNull()
        ->and($ubah(['voided_at' => now()->addDay()]))->toBe('P0001')
        ->and($ubah(['voided_at' => null]))->toBe('P0001');
});

it('menolak catatan dihapus, satu per satu maupun sekaligus', function (string $perintah) {
    TaxIdentityRecord::factory()->create();
    TaxIdentityRecord::factory()->voided()->create();

    expect(sqlstateIdentitasPajak(fn () => DB::statement($perintah)))->toBe('P0001')
        ->and(DB::table('tax_identity_records')->count())->toBe(2);
})->with([
    'DELETE FROM tax_identity_records',
    'DELETE FROM tax_identity_records WHERE voided_at IS NOT NULL',
    'TRUNCATE tax_identity_records',
    'TRUNCATE employees CASCADE',
]);

it('menolak karyawan yang punya catatan dihapus lewat SQL', function () {
    $catatan = TaxIdentityRecord::factory()->voided()->create();

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table('employees')->delete($catatan->employee_id)))->toBe('tax_identity_records_employee_id_foreign');
});

it('menolak dua catatan di tanggal berlaku yang sama, kecuali yang lama dibatalkan', function () {
    $lama = TaxIdentityRecord::factory()->create();
    $kembar = ['employee_id' => $lama->employee_id, 'effective_from' => '2027-01-01'];

    expect(penolakIdentitasPajak($kembar))->toBe('tax_identity_records_employee_id_effective_from_unique');

    $lama->forceFill(['voided_at' => '2027-02-03 04:05:06'])->save();

    expect(penolakIdentitasPajak($kembar))->toBeNull()
        ->and(AlatUjiOrganisasi::riwayat($lama)[1])->toEqual(['updated', ['voided_at' => null], ['voided_at' => '2027-02-03 04:05:06']]);
});

it('menolak semua aksi atas catatan identitas pajak lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(TaxIdentityRecord::class))->toBe([]);
});

it('membuat lagi tabel dan penjagaannya setelah migrasinya turun', function () {
    $migrasi = require database_path('migrations/2026_12_31_000300_create_tax_identity_records_table.php');
    $isi = fn () => [Schema::hasTable('tax_identity_records'), DB::table('pg_proc')->where('proname', 'tax_identity_records_void_only')->exists()];

    $migrasi->down();
    expect($isi())->toBe([false, false]);

    $migrasi->up();
    expect($isi())->toBe([true, true])
        ->and(sqlstateIdentitasPajak(fn () => DB::table('tax_identity_records')->delete()))->toBe('P0001');
});
