<?php

use App\Models\User;
use App\Modules\Contracts\Actions\SaveEmploymentContract;
use App\Modules\Contracts\Enums\ContractType;
use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

beforeEach(function () {
    $this->orang = Employee::factory()->create();
    $this->badan = LegalEntity::factory()->create();
    $this->pencatat = User::factory()->create();
});

/** Menyimpan kontrak orang ini lewat Action. Jenisnya PKWT bila $berakhir terisi, selain itu PKWTT. */
function simpanKontrak(string $mulai, ?string $berakhir = null, ?string $percobaan = null, ?ContractType $jenis = null, ?LegalEntity $badan = null): EmploymentContract
{
    $tanggal = fn (?string $hari): ?DateTimeImmutable => $hari === null ? null : new DateTimeImmutable($hari);

    return app(SaveEmploymentContract::class)->handle(test()->orang, $badan ?? test()->badan, $jenis ?? ($berakhir === null ? ContractType::Permanent : ContractType::FixedTerm),
        new DateTimeImmutable($mulai), $tanggal($berakhir), $tanggal($percobaan), test()->pencatat);
}

const TUMPANG_TINDIH = 'Karyawan ini sudah punya kontrak di rentang tanggal itu.';

it('menyimpan kontrak beserta badan hukum dan pencatatnya, dan mencatatnya di riwayat perubahan', function (array $isi, array $tersimpan) {
    $kontrak = simpanKontrak(...$isi);
    $tersimpan = ['employee_id' => $this->orang->id, 'legal_entity_id' => $this->badan->id, 'recorder_id' => $this->pencatat->id, ...$tersimpan];

    expect($kontrak->fresh()->toArray())->toMatchArray([...$tersimpan, 'ended_on' => null, 'voided_at' => null])
        ->and(AlatUjiOrganisasi::riwayat($kontrak))->toEqual([['created', [], $tersimpan]]);
})->with([
    'PKWT' => [['2027-01-01', '2027-12-31'], ['type' => 'pkwt', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'probation_ends_on' => null]],
    'PKWT satu hari' => [['2027-01-01', '2027-01-01'], ['type' => 'pkwt', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-01', 'probation_ends_on' => null]],
    'PKWTT' => [['2027-01-01'], ['type' => 'pkwtt', 'starts_on' => '2027-01-01', 'ends_on' => null, 'probation_ends_on' => null]],
    'PKWTT dengan masa percobaan' => [['2027-01-01', null, '2027-03-31'], ['type' => 'pkwtt', 'starts_on' => '2027-01-01', 'ends_on' => null, 'probation_ends_on' => '2027-03-31']],
]);

it('menolak isian yang tidak sah dengan pesan untuk pengguna, tanpa menyimpan apa pun', function (array $isi, string $pesan) {
    expect(fn () => simpanKontrak(...$isi))->toThrow(ContractRejected::class, $pesan)
        ->and(EmploymentContract::query()->count())->toBe(0);
})->with([
    'PKWT tanpa tanggal berakhir' => [['2027-01-01', 'jenis' => ContractType::FixedTerm], 'PKWT wajib punya tanggal berakhir.'],
    'PKWTT dengan tanggal berakhir' => [['2027-01-01', '2027-12-31', 'jenis' => ContractType::Permanent], 'PKWTT tidak punya tanggal berakhir.'],
    'PKWT dengan masa percobaan' => [['2027-01-01', '2027-12-31', '2027-03-31'], 'PKWT tidak boleh punya masa percobaan.'],
    'berakhir sebelum mulai' => [['2027-01-01', '2026-12-31'], 'Tanggal berakhir tidak boleh sebelum tanggal mulai.'],
    'masa percobaan berakhir sebelum mulai' => [['2027-01-01', null, '2026-12-31'], 'Masa percobaan tidak boleh berakhir sebelum tanggal mulai.'],
]);

it('menolak tanggal yang membawa jam', function (array $isi) {
    expect(fn () => simpanKontrak(...$isi))->toThrow(InvalidArgumentException::class, 'Tanggal kontrak tidak boleh membawa jam.');
})->with([[['2027-01-01 07:00']], [['2027-01-01', '2027-12-31 07:00']], [['2027-01-01', null, '2027-03-31 07:00']]]);

it('menerima kontrak berikutnya paling cepat sehari setelah kontrak lama berakhir, juga di badan hukum lain', function (Closure $badan) {
    simpanKontrak('2027-01-01', '2027-12-31');

    foreach (['2027-06-01', '2027-12-31'] as $mulai) {
        expect(fn () => simpanKontrak($mulai, '2028-12-31', badan: $badan()))->toThrow(ContractRejected::class, TUMPANG_TINDIH);
    }

    expect(simpanKontrak('2028-01-01', '2028-12-31', badan: $badan())->exists)->toBeTrue();
})->with(['badan hukum sama' => [fn () => null], 'badan hukum lain' => [fn () => LegalEntity::factory()->create()]]);

it('memakai tanggal diakhiri untuk karyawan PKWTT yang masuk lagi atau pindah badan hukum', function (Closure $badan) {
    EmploymentContract::factory()->permanent()->ended('2027-06-30')->create(['employee_id' => $this->orang->id, 'legal_entity_id' => $this->badan->id]);

    expect(fn () => simpanKontrak('2027-06-30', badan: $badan()))->toThrow(ContractRejected::class, TUMPANG_TINDIH)
        ->and(simpanKontrak('2027-07-01', badan: $badan())->exists)->toBeTrue();
})->with(['masuk lagi' => [fn () => null], 'pindah badan hukum' => [fn () => LegalEntity::factory()->create()]]);

it('memakai lagi tanggal kontrak yang dibatalkan, dan tidak menghitung kontrak orang lain', function () {
    EmploymentContract::factory()->permanent()->voided()->create(['employee_id' => $this->orang->id]);
    EmploymentContract::factory()->permanent()->create();

    expect(simpanKontrak('2027-01-01')->exists)->toBeTrue();
});

it('menolak orang kedua yang menyimpan kontrak tumpang tindih bersamaan', function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    DB::transaction(fn () => [Employee::factory()->create(), LegalEntity::factory()->create(), User::factory()->create()]);
    $simpan = 'app(App\Modules\Contracts\Actions\SaveEmploymentContract::class)->handle(App\Modules\Organization\Models\Employee::query()->firstOrFail(),
        App\Modules\Organization\Models\LegalEntity::query()->firstOrFail(), App\Modules\Contracts\Enums\ContractType::Permanent, new DateTimeImmutable("2027-01-01"), null, null, App\Models\User::query()->firstOrFail());';

    $hasil = AlatUjiOrganisasi::bersamaan(function () use ($simpan) {
        eval($simpan);
        // Karyawannya ikut dikunci, supaya dua kontrak tidak bisa saling menunggu di constraint-nya.
        expect(AlatUjiOrganisasi::galatKoneksiLain('select id from employees for no key update nowait'))->toBe('55P03');
    }, $simpan);

    expect($hasil)->toStartWith('ContractRejected 0 '.TUMPANG_TINDIH)
        ->and(EmploymentContract::query()->count())->toBe(1);
});
