<?php

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** Baris penempatan karyawan aktif yang lengkap, dengan atasan, untuk ditulis lewat SQL. */
function barisPenempatan(array $isi = []): array
{
    return [...EmployeeAssignment::factory()->raw(['manager_id' => Employee::factory()]), 'created_at' => now(), ...$isi];
}

/** Nama constraint yang menolak baris ini di database, atau null bila tersimpan. */
function penolakPenempatan(array $baris): ?string
{
    return AlatUjiOrganisasi::penolak(fn () => DB::table('employee_assignments')->insert($baris));
}

it('menyimpan tanggal tanpa jam, dan hanya mencatat id, tanggal, dan status di riwayat perubahan', function () {
    $penempatan = EmployeeAssignment::factory()->temporary()->create(['manager_id' => Employee::factory()]);
    $isi = array_diff_key((array) DB::table('employee_assignments')->sole(), ['id' => true, 'created_at' => true, 'voided_at' => true]);

    expect($isi['effective_from'])->toBe('2027-01-01')
        ->and(Schema::getColumnType('employee_assignments', 'effective_from'))->toBe('date')
        ->and($penempatan->fresh()->toArray()['effective_from'])->toBe('2027-01-01')
        ->and($penempatan->fresh()->status)->toBe(AssignmentStatus::Active)
        // Setiap kolom tercatat apa adanya, tanpa ada yang tersamar.
        ->and(AlatUjiOrganisasi::riwayat($penempatan))->toEqual([['created', [], $isi]]);
});

it('tidak punya kolom teks bebas', function () {
    $teks = array_filter(Schema::getColumns('employee_assignments'), fn (array $kolom): bool => ! in_array($kolom['type_name'], ['int8', 'date', 'timestamptz'], true));

    // Isi status dibatasi CHECK.
    expect(array_column($teks, 'name'))->toBe(['status']);
});

it('hanya menerima status yang ada di enum', function () {
    $kosong = EmployeeAssignment::factory()->exited()->raw(['created_at' => now()]);
    $penolak = [];

    foreach (['onboarding', 'active', 'exited', 'did_not_join', 'Active', 'keluar', ''] as $status) {
        $isi = in_array($status, ['exited', 'did_not_join'], true) ? $kosong : barisPenempatan();
        $penolak[$status] = penolakPenempatan([...$isi, 'employee_id' => Employee::factory()->create()->id, 'status' => $status]);
    }

    expect(array_keys($penolak, null, true))->toBe(array_column(AssignmentStatus::cases(), 'value'))
        ->and(array_unique(array_filter($penolak)))->toBe(['Active' => 'employee_assignments_status_check'])
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('employee_assignments')->insert([...$kosong, 'status' => null])))->toContain('SQLSTATE[23502]');
});

it('memeriksa setiap status dengan setiap kombinasi kolom yang terisi dan kosong', function () {
    $lengkap = EmployeeAssignment::factory()->temporary()->raw(['manager_id' => Employee::factory(), 'created_at' => now()]);
    $awal = AssignmentReason::query()->where('code', 'initial_placement')->sole()->id;
    $wajib = ['legal_entity_id', 'branch_id', 'department_id', 'position_id', 'reason_id'];
    $kolom = [...$wajib, 'manager_id', 'original_position_id'];
    $diterima = [];

    foreach (AssignmentStatus::cases() as $status) {
        foreach (range(0, 2 ** count($kolom) - 1) as $bit) {
            $kosong = array_values(array_filter($kolom, fn (string $satu, int $urutan): bool => ($bit >> $urutan & 1) === 1, ARRAY_FILTER_USE_BOTH));
            // Alasannya mengikuti jabatan asli, supaya yang diuji di sini hanya kelengkapannya.
            $alasan = in_array('original_position_id', $kosong, true) ? ['reason_id' => $awal] : [];
            $baris = [...$lengkap, ...$alasan, ...array_fill_keys($kosong, null), 'status' => $status->value];
            $bekerja = in_array($status, [AssignmentStatus::Onboarding, AssignmentStatus::Active], true);
            $sah = $bekerja ? array_intersect($wajib, $kosong) === [] : $kosong === $kolom;

            // Tanggal berbeda, supaya baris yang diterima tidak menghalangi baris berikutnya.
            $baris['effective_from'] = date('Y-m-d', strtotime('2027-01-01') + 86400 * (count($diterima) + 1));
            expect(penolakPenempatan($baris))->toBe($sah ? null : 'employee_assignments_completeness_check', "{$status->value} tanpa ".implode(', ', $kosong));

            if ($sah) {
                $diterima[] = $status->value;
            }
        }
    }

    // Yang bekerja boleh dengan atau tanpa atasan dan jabatan asli. Yang tidak bekerja harus kosong semuanya.
    expect(array_count_values($diterima))->toBe(['onboarding' => 4, 'active' => 4, 'exited' => 1, 'did_not_join' => 1]);
});

it('menolak karyawan menjadi atasan dirinya sendiri', function () {
    $baris = barisPenempatan();

    expect(penolakPenempatan([...$baris, 'manager_id' => $baris['employee_id']]))->toBe('employee_assignments_manager_id_check')
        ->and(penolakPenempatan($baris))->toBeNull();
});

it('menolak cabang, departemen, dan jabatan yang tidak dipakai badan hukumnya', function (string $kolom) {
    [$baris, $lain] = [barisPenempatan(), barisPenempatan()];

    expect(penolakPenempatan([...$baris, $kolom => $lain[$kolom]]))->toBe("employee_assignments_{$kolom}_foreign")
        ->and(penolakPenempatan([...$baris, 'legal_entity_id' => $lain['legal_entity_id'], ...array_diff_key(
            array_intersect_key($lain, ['branch_id' => 1, 'department_id' => 1, 'position_id' => 1]), [$kolom => 1])]))->toBe("employee_assignments_{$kolom}_foreign")
        ->and(penolakPenempatan($baris))->toBeNull();
})->with(['branch_id', 'department_id', 'position_id']);

it('menolak cabang dan penanda yang sudah dipakai pindah badan hukum atau dihapus, juga bila barisnya dibatalkan', function (string $tabel, string $kunci, string $kolom) {
    $penempatan = EmployeeAssignment::factory()->voided()->create();
    $baris = DB::table($tabel)->where([$kunci => $penempatan->getAttribute($kolom), 'legal_entity_id' => $penempatan->legal_entity_id]);
    $pindah = ['legal_entity_id' => LegalEntity::factory()->create()->id];

    expect($baris->count())->toBe(1)
        ->and(AlatUjiOrganisasi::penolak(fn () => $baris->clone()->update($pindah)))->toBe("employee_assignments_{$kolom}_foreign")
        ->and(AlatUjiOrganisasi::penolak(fn () => $baris->clone()->delete()))->toBe("employee_assignments_{$kolom}_foreign")
        // Yang belum pernah dipakai tetap bisa.
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('branches')->where('id', Branch::factory()->create()->id)->update($pindah)))->toBeNull();
})->with([
    ['branches', 'id', 'branch_id'],
    ['legal_entity_departments', 'department_id', 'department_id'],
    ['legal_entity_positions', 'position_id', 'position_id'],
]);

it('menolak karyawan, atasan, alasan, dan jabatan asli yang sudah dipakai dihapus', function (string $tabel, string $kolom) {
    // Alasan bawaan sudah dijaga trigger miliknya sendiri, jadi foreign key-nya diuji dengan alasan buatan HR.
    $alasan = $kolom === 'reason_id' ? ['reason_id' => AssignmentReason::factory()] : [];
    $penempatan = EmployeeAssignment::factory()->temporary()->create(['manager_id' => Employee::factory(), ...$alasan, ...($alasan === [] ? [] : ['original_position_id' => null])]);
    $id = $penempatan->getAttribute($kolom);

    // Golongannya ikut dihapus, supaya bukan riwayat golongan yang menolak penghapusan jabatan.
    expect(AlatUjiOrganisasi::penolak(function () use ($tabel, $id) {
        DB::table('position_grades')->where('position_id', $tabel === 'positions' ? $id : 0)->delete();
        DB::table($tabel)->delete($id);
    }))->toBe("employee_assignments_{$kolom}_foreign");
})->with([['employees', 'employee_id'], ['employees', 'manager_id'], ['assignment_reasons', 'reason_id'], ['positions', 'original_position_id']]);

it('menolak dua penempatan di tanggal yang sama, kecuali yang lama dibatalkan', function () {
    $baris = barisPenempatan();
    $batalkan = fn () => DB::table('employee_assignments')->whereNull('voided_at')
        ->where('employee_id', $baris['employee_id'])->where('effective_from', $baris['effective_from'])->update(['voided_at' => now()]);

    expect(penolakPenempatan($baris))->toBeNull()
        ->and(penolakPenempatan($baris))->toBe('employee_assignments_employee_id_effective_from_unique')
        // Status lain tetap terhitung baris di tanggal yang sama.
        ->and(penolakPenempatan([...EmployeeAssignment::factory()->exited()->raw(['created_at' => now()]), 'employee_id' => $baris['employee_id']]))
        ->toBe('employee_assignments_employee_id_effective_from_unique')
        ->and(penolakPenempatan([...$baris, 'effective_from' => '2027-01-02']))->toBeNull()
        ->and(penolakPenempatan([...$baris, 'employee_id' => Employee::factory()->create()->id]))->toBeNull();

    // Dibatalkan lalu diganti dalam satu transaksi, dua kali, supaya dua baris batal di tanggal yang sama juga diterima.
    foreach ([1, 2] as $kali) {
        expect(AlatUjiOrganisasi::penolak(fn () => [$batalkan(), DB::table('employee_assignments')->insert($baris)]))->toBeNull();
    }
});

it('tidak berubah saat pengguna yang mencatat dihapus', function () {
    $penempatan = EmployeeAssignment::factory()->create();
    $semula = DB::table('employee_assignments')->sole();

    User::query()->findOrFail($penempatan->recorder_id)->delete();

    expect(User::query()->whereKey($penempatan->recorder_id)->exists())->toBeFalse()
        ->and(DB::table('employee_assignments')->sole())->toEqual($semula);
});

it('menolak pencatat yang kosong, dan nomor sepanjang NIK sebagai id pencatat', function (?int $id, string $penolak) {
    expect(penolakPenempatan(barisPenempatan(['recorder_id' => $id])))->toContain($penolak);
})->with([
    [null, 'SQLSTATE[23502]'],
    [0, 'employee_assignments_recorder_id_check'],
    [1_000_000_000_000, 'employee_assignments_recorder_id_check'],
]);

it('tidak menulis data karyawan di pesan galat', function (array $isi, string $sqlstate) {
    $baris = barisPenempatan(['employee_id' => Employee::factory()->create(['id' => 7_654_321])->id, 'effective_from' => '2031-08-17']);
    EmployeeAssignment::factory()->create(['employee_id' => 7_654_321, 'effective_from' => '2031-08-18']);

    try {
        DB::transaction(fn () => (new EmployeeAssignment)->forceFill([...$baris, ...$isi])->save());
    } catch (QueryException $galat) {
    }

    $pesan = isset($galat) ? $galat->getMessage().$galat->getPrevious()?->getMessage() : '';
    expect($pesan)->toContain("SQLSTATE[{$sqlstate}]")->not->toContain('7654321')->not->toContain('2031-08');
})->with([
    'CHECK' => [['manager_id' => 7_654_321], '23514'],
    'kolom wajib' => [['status' => null], '23502'],
    'foreign key' => [['branch_id' => 76_543_210], '23503'],
    'tanggal ganda' => [['effective_from' => '2031-08-18'], '23505'],
]);

it('menghasilkan baris yang sah lewat factory untuk setiap status', function (string $bentuk, string $status, bool $punyaUnit) {
    $penempatan = EmployeeAssignment::factory()->{$bentuk}()->create()->fresh();

    expect([$penempatan->status->value, $penempatan->branch_id !== null, $penempatan->original_position_id !== null, $penempatan->voided_at !== null])
        ->toBe([$status, $punyaUnit, $bentuk === 'temporary', $bentuk === 'voided']);

    // Pemeriksaan yang biasanya menunggu commit, misalnya jabatan tanpa golongan.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
})->with([
    ['onboarding', 'onboarding', true], ['exited', 'exited', false], ['didNotJoin', 'did_not_join', false],
    ['temporary', 'active', true], ['voided', 'active', true],
]);

it('punya index untuk mencari bawahan langsung', function () {
    expect(array_column(Schema::getIndexes('employee_assignments'), 'columns', 'name'))->toMatchArray(['employee_assignments_manager_id_index' => ['manager_id']]);
});

it('menolak semua aksi atas penempatan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(EmployeeAssignment::class))->toBe([]);
});

it('membuat lagi tabel penempatan setelah migrasinya turun', function () {
    $migrasi = require database_path('migrations/2026_12_26_000100_create_employee_assignments_table.php');

    $migrasi->down();
    expect(Schema::hasTable('employee_assignments'))->toBeFalse();

    $migrasi->up();
    expect(Schema::hasTable('employee_assignments'))->toBeTrue();
});
