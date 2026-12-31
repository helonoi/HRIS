<?php

use App\Models\User;
use App\Modules\Contracts\Enums\ContractType;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** Yang menolak baris ini bila ditulis lewat SQL langsung, atau null bila tersimpan. Bawaannya PKWT selama tahun 2027. */
function penolakKontrak(array $isi): ?string
{
    $baris = [...EmploymentContract::factory()->raw($isi), 'created_at' => now()];

    return AlatUjiOrganisasi::penolak(fn () => DB::table('employment_contracts')->insert($baris));
}

const PKWTT_UJI = ['type' => 'pkwtt', 'ends_on' => null];

it('menolak isi yang tidak sah lewat SQL langsung', function (array $isi, ?string $penolak) {
    expect(penolakKontrak($isi))->toBe($penolak === null ? null : "employment_contracts_{$penolak}");
})->with([
    'PKWT' => [[], null],
    'PKWT satu hari' => [['ends_on' => '2027-01-01'], null],
    'PKWT tanpa tanggal berakhir' => [['ends_on' => null], 'ends_on_check'],
    'PKWT berakhir sebelum mulai' => [['ends_on' => '2026-12-31'], 'ends_on_check'],
    'PKWT dengan masa percobaan' => [['probation_ends_on' => '2027-03-31'], 'probation_check'],
    'PKWT diakhiri di hari pertama' => [['ended_on' => '2027-01-01'], null],
    'PKWT diakhiri sehari sebelum berakhir' => [['ended_on' => '2027-12-30'], null],
    'PKWT diakhiri tepat di tanggal berakhirnya' => [['ended_on' => '2027-12-31'], 'ended_on_check'],
    'PKWT diakhiri sebelum mulai' => [['ended_on' => '2026-12-31'], 'ended_on_check'],
    'PKWTT' => [PKWTT_UJI, null],
    'PKWTT dengan tanggal berakhir' => [['type' => 'pkwtt'], 'ends_on_check'],
    'PKWTT dengan masa percobaan' => [[...PKWTT_UJI, 'probation_ends_on' => '2027-03-31'], null],
    'PKWTT dengan masa percobaan sebelum mulai' => [[...PKWTT_UJI, 'probation_ends_on' => '2026-12-31'], 'probation_check'],
    'PKWTT diakhiri' => [[...PKWTT_UJI, 'ended_on' => '2030-01-01'], null],
    'PKWTT diakhiri sebelum mulai' => [[...PKWTT_UJI, 'ended_on' => '2026-12-31'], 'ended_on_check'],
    'jenis lain' => [[...PKWTT_UJI, 'type' => 'magang'], 'type_check'],
    'mulai tanpa batas' => [[...PKWTT_UJI, 'starts_on' => '-infinity'], 'finite_check'],
    'berakhir tanpa batas' => [['ends_on' => 'infinity'], 'finite_check'],
    'masa percobaan tanpa batas' => [[...PKWTT_UJI, 'probation_ends_on' => 'infinity'], 'finite_check'],
    'diakhiri tanpa batas' => [[...PKWTT_UJI, 'ended_on' => 'infinity'], 'finite_check'],
    'id pencatat nol' => [['recorder_id' => 0], 'recorder_id_check'],
    'nomor sepanjang NIK sebagai id pencatat' => [['recorder_id' => 9_900_000_000_000_000], 'recorder_id_check'],
]);

it('mewajibkan karyawan, badan hukum, jenis, tanggal mulai, dan pencatat', function (string $kolom) {
    expect(penolakKontrak([$kolom => null]))->toContain('SQLSTATE[23502]');
})->with(['employee_id', 'legal_entity_id', 'type', 'starts_on', 'recorder_id']);

it('menolak kontrak yang tumpang tindih lewat SQL langsung, juga dengan badan hukum berbeda', function () {
    $kontrak = EmploymentContract::factory()->create();
    $lain = fn (array $isi): ?string => penolakKontrak(['employee_id' => $kontrak->employee_id, ...$isi]);

    expect($lain(['starts_on' => '2027-12-31', 'ends_on' => '2028-12-31']))->toBe('employment_contracts_no_overlap')
        ->and($lain(['starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'legal_entity_id' => $kontrak->legal_entity_id]))->toBe('employment_contracts_no_overlap')
        ->and($lain([...PKWTT_UJI, 'starts_on' => '2026-01-01']))->toBe('employment_contracts_no_overlap')
        ->and($lain(['voided_at' => now()]))->toBeNull()
        ->and($lain(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']))->toBeNull()
        ->and($lain([...PKWTT_UJI, 'starts_on' => '2028-01-01']))->toBeNull()
        ->and(penolakKontrak([]))->toBeNull();
});

it('memakai tanggal diakhiri, bila terisi, untuk memeriksa tumpang tindih', function (array $isi) {
    $kontrak = EmploymentContract::factory()->ended('2027-06-30')->create($isi);
    $berikutnya = fn (string $mulai): ?string => penolakKontrak(['employee_id' => $kontrak->employee_id, 'starts_on' => $mulai]);

    expect($berikutnya('2027-06-30'))->toBe('employment_contracts_no_overlap')
        ->and($berikutnya('2027-07-01'))->toBeNull();
})->with(['PKWT' => [[]], 'PKWTT' => [PKWTT_UJI]]);

it('menolak karyawan dan badan hukum yang sudah punya kontrak dihapus, juga bila kontraknya dibatalkan', function (string $tabel, string $kolom) {
    $kontrak = EmploymentContract::factory()->voided()->create();

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table($tabel)->delete($kontrak->getAttribute($kolom))))->toBe("employment_contracts_{$kolom}_foreign");
})->with([['employees', 'employee_id'], ['legal_entities', 'legal_entity_id']]);

it('tidak berubah saat pengguna yang mencatat dihapus', function () {
    $kontrak = EmploymentContract::factory()->create();
    User::query()->findOrFail($kontrak->recorder_id)->delete();

    expect($kontrak->fresh()->recorder_id)->toBe($kontrak->recorder_id);
});

it('mencatat kontrak di riwayat perubahan, dan menyamarkan kolom di luar daftar yang disetujui', function () {
    Schema::table('employment_contracts', fn ($table) => $table->text('kolom_baru')->nullable());
    $kontrak = EmploymentContract::factory()->permanent()->create(['probation_ends_on' => '2027-03-31', 'kolom_baru' => 'rahasia']);
    $ids = ['employee_id' => $kontrak->employee_id, 'legal_entity_id' => $kontrak->legal_entity_id, 'recorder_id' => $kontrak->recorder_id];

    $kontrak->forceFill(['ended_on' => '2027-06-30'])->save();
    $kontrak->forceFill(['voided_at' => '2027-07-01 02:03:04'])->save();

    expect(AlatUjiOrganisasi::riwayat($kontrak))->toEqual([
        ['created', [], [...$ids, 'type' => 'pkwtt', 'starts_on' => '2027-01-01', 'ends_on' => null, 'probation_ends_on' => '2027-03-31', 'kolom_baru' => '[BERUBAH]']],
        ['updated', ['ended_on' => null], ['ended_on' => '2027-06-30']],
        ['updated', ['voided_at' => null], ['voided_at' => '2027-07-01 02:03:04']],
    ]);
});

it('hanya punya kolom yang disetujui, dan mengirim tanggalnya tanpa jam', function () {
    $kontrak = EmploymentContract::factory()->ended('2027-06-30')->create()->fresh();

    expect(Schema::getColumnListing('employment_contracts'))->toEqualCanonicalizing(['id', 'employee_id', 'legal_entity_id', 'type',
        'starts_on', 'ends_on', 'probation_ends_on', 'ended_on', 'recorder_id', 'voided_at', 'created_at'])
        ->and($kontrak->type)->toBe(ContractType::FixedTerm)
        ->and($kontrak->toArray())->toMatchArray(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'ended_on' => '2027-06-30']);
});

it('tidak menulis isi kontrak di pesan galat', function (array $isi, string $sqlstate) {
    $kontrak = EmploymentContract::factory()->create(['legal_entity_id' => LegalEntity::factory()->create(['id' => 7_654_321])]);

    expect(fn () => $kontrak->replicate()->forceFill($isi)->save())->toThrow(function (QueryException $galat) use ($sqlstate) {
        expect($galat->getMessage().$galat->getPrevious()?->getMessage())->toContain("SQLSTATE[{$sqlstate}]")->not->toContain('7654321')->not->toContain('2027-');
    });
})->with([[[], '23P01'], [['ends_on' => null], '23514']]);

it('menolak semua aksi atas kontrak lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(EmploymentContract::class))->toBe([]);
});
