<?php

use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\Position;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** SQLSTATE yang menolak perintah ini, atau null bila diterima. */
function sqlstatePenempatan(Closure $perintah): ?string
{
    try {
        DB::transaction(fn () => $perintah());
    } catch (QueryException $galat) {
        return (string) $galat->getCode();
    }

    return null;
}

it('menolak setiap perubahan pada penempatan selain membatalkannya satu kali', function () {
    $penempatan = EmployeeAssignment::factory()->temporary()->create(['manager_id' => Employee::factory()]);
    $ubah = fn (array $isi) => sqlstatePenempatan(fn () => DB::table('employee_assignments')->where('id', $penempatan->id)->update($isi));
    $lain = [
        'id' => 0, 'employee_id' => 0, 'effective_from' => '2027-01-02', 'status' => 'onboarding', 'legal_entity_id' => 0, 'branch_id' => 0,
        'department_id' => 0, 'position_id' => 0, 'manager_id' => null, 'reason_id' => 0, 'original_position_id' => null, 'recorder_id' => 0,
        'created_at' => '2027-01-01 00:00:00+00', 'corrects_id' => 0,
    ];

    // Semua kolom, supaya kolom baru yang lupa dijaga membuat tes ini gagal.
    expect([...array_keys($lain), 'voided_at'])->toEqualCanonicalizing(Schema::getColumnListing('employee_assignments'));

    foreach ($lain as $kolom => $nilai) {
        expect($penempatan->fresh()->getRawOriginal($kolom))->not->toBe($nilai, $kolom)
            ->and($ubah([$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and($ubah([$kolom => $nilai, 'voided_at' => now()]))->toBe('P0001', $kolom);
    }

    // Perintah yang tidak mengubah apa pun juga ditolak.
    expect($ubah(['voided_at' => null]))->toBe('P0001')
        ->and($ubah(['voided_at' => now()]))->toBeNull()
        ->and($ubah(['voided_at' => now()->addDay()]))->toBe('P0001')
        ->and($ubah(['voided_at' => null]))->toBe('P0001');
});

it('mencatat pembatalan lewat model di riwayat perubahan', function () {
    $penempatan = EmployeeAssignment::factory()->create();
    $penempatan->forceFill(['voided_at' => '2027-02-03 04:05:06'])->save();

    expect(AlatUjiOrganisasi::riwayat($penempatan)[1])->toEqual(['updated', ['voided_at' => null], ['voided_at' => '2027-02-03 04:05:06']]);
});

it('menolak penempatan dihapus, satu per satu maupun sekaligus', function (string $perintah) {
    EmployeeAssignment::factory()->create();
    EmployeeAssignment::factory()->voided()->create();

    expect(sqlstatePenempatan(fn () => DB::statement($perintah)))->toBe('P0001')
        ->and(DB::table('employee_assignments')->count())->toBe(2);
})->with([
    'DELETE FROM employee_assignments',
    'DELETE FROM employee_assignments WHERE voided_at IS NOT NULL',
    'TRUNCATE employee_assignments',
    'TRUNCATE employees CASCADE',
]);

it('hanya menerima jabatan asli pada alasan penugasan sementara, dan mewajibkannya di sana', function () {
    [$jabatan, $hasil] = [Position::factory()->create()->id, []];

    foreach ([...AssignmentReason::query()->get(), AssignmentReason::factory()->create()] as $alasan) {
        foreach (['tanpa' => null, 'dengan' => $jabatan] as $kunci => $asli) {
            $baris = [...EmployeeAssignment::factory()->raw(['reason_id' => $alasan->id, 'original_position_id' => $asli]), 'created_at' => now()];
            $hasil[$alasan->code->value ?? 'buatan HR'][$kunci] = sqlstatePenempatan(fn () => DB::table('employee_assignments')->insert($baris));
        }
    }

    expect($hasil)->toHaveCount(11)
        ->and($hasil['temporary_assignment'])->toBe(['tanpa' => '23514', 'dengan' => null])
        ->and(array_unique(array_diff_key($hasil, ['temporary_assignment' => true]), SORT_REGULAR))->toBe(['initial_placement' => ['tanpa' => null, 'dengan' => '23514']])
        ->and(sqlstatePenempatan(fn () => EmployeeAssignment::factory()->exited()->create()))->toBeNull();
});

it('melepas penjagaan penempatan saat migrasinya turun, dan memasangnya lagi saat naik', function () {
    $migrasi = require database_path('migrations/2026_12_26_000101_protect_employee_assignments.php');
    $hapus = fn () => sqlstatePenempatan(fn () => DB::table('employee_assignments')->delete());
    $fungsi = fn () => DB::table('pg_proc')->where('proname', 'like', 'employee_assignments_%')->count();

    $migrasi->down();
    expect([$hapus(), $fungsi()])->toBe([null, 0]);

    $migrasi->up();
    expect([$hapus(), $fungsi()])->toBe(['P0001', 2]);
});
