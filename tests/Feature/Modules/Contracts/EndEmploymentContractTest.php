<?php

use App\Models\User;
use App\Modules\Contracts\Actions\EndEmploymentContract;
use App\Modules\Contracts\Actions\SaveEmploymentContract;
use App\Modules\Contracts\Actions\VoidEmploymentContract;
use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Mengakhiri dan membatalkan kontrak. Kontrak dari factory berlaku 1 Januari sampai 31 Desember 2027, atau tanpa batas untuk PKWTT.
 */

function akhiriKontrak(EmploymentContract $kontrak, string $hari): void
{
    app(EndEmploymentContract::class)->handle($kontrak, new DateTimeImmutable($hari));
}

function batalkanKontrak(EmploymentContract $kontrak): void
{
    app(VoidEmploymentContract::class)->handle($kontrak);
}

/** Kontrak baru dengan karyawan, jenis, tanggal berakhir, dan pencatat yang sama. */
function kontrakPengganti(EmploymentContract $lama, string $mulai, ?LegalEntity $badan = null): EmploymentContract
{
    return app(SaveEmploymentContract::class)->handle(Employee::query()->findOrFail($lama->employee_id), $badan ?? LegalEntity::query()->findOrFail($lama->legal_entity_id),
        $lama->type, new DateTimeImmutable($mulai), $lama->ends_on, null, User::query()->findOrFail($lama->recorder_id));
}

dataset('kedua jenis', ['PKWT' => [fn () => EmploymentContract::factory()->create()], 'PKWTT' => [fn () => EmploymentContract::factory()->permanent()->create()]]);

it('mengakhiri kontrak, sehingga kontrak berikutnya bisa mulai sehari sesudahnya', function (EmploymentContract $kontrak, Closure $badan) {
    akhiriKontrak($kontrak, '2027-06-30');

    expect(AlatUjiOrganisasi::riwayat($kontrak)[1])->toEqual(['updated', ['ended_on' => null], ['ended_on' => '2027-06-30']])
        ->and(fn () => kontrakPengganti($kontrak, '2027-06-30', $badan()))->toThrow(ContractRejected::class, 'sudah punya kontrak di rentang tanggal itu')
        ->and(kontrakPengganti($kontrak, '2027-07-01', $badan())->exists)->toBeTrue();
})->with('kedua jenis')->with(['masuk lagi' => [fn () => null], 'pindah badan hukum' => [fn () => LegalEntity::factory()->create()]]);

it('menerima hari pertama kontrak sebagai tanggal diakhiri, dan hari sebelum PKWT berakhir', function (string $hari) {
    $kontrak = EmploymentContract::factory()->create();
    akhiriKontrak($kontrak, $hari);

    expect($kontrak->fresh()->ended_on->format('Y-m-d'))->toBe($hari);
})->with(['2027-01-01', '2027-12-30']);

it('menolak tanggal diakhiri di luar masa kontrak, tanpa mengubah apa pun', function (EmploymentContract $kontrak, string $hari, string $pesan) {
    expect(fn () => akhiriKontrak($kontrak, $hari))->toThrow(ContractRejected::class, $pesan)
        ->and($kontrak->fresh()->ended_on)->toBeNull()
        ->and(AlatUjiOrganisasi::riwayat($kontrak))->toHaveCount(1);
})->with([
    'PKWT sebelum mulai' => [fn () => EmploymentContract::factory()->create(), '2026-12-31', 'Tanggal diakhiri tidak boleh sebelum tanggal mulai.'],
    'PKWT tepat di tanggal berakhir' => [fn () => EmploymentContract::factory()->create(), '2027-12-31', 'Tanggal diakhiri harus sebelum tanggal berakhir di kontraknya.'],
    'PKWT sesudah tanggal berakhir' => [fn () => EmploymentContract::factory()->create(), '2028-01-01', 'Tanggal diakhiri harus sebelum tanggal berakhir di kontraknya.'],
    'PKWTT sebelum mulai' => [fn () => EmploymentContract::factory()->permanent()->create(), '2026-12-31', 'Tanggal diakhiri tidak boleh sebelum tanggal mulai.'],
]);

it('menolak tanggal diakhiri yang membawa jam', function () {
    expect(fn () => akhiriKontrak(EmploymentContract::factory()->create(), '2027-06-30 07:00'))->toThrow(InvalidArgumentException::class, 'Tanggal kontrak tidak boleh membawa jam.');
});

it('hanya mengakhiri satu kali, juga bila datanya dibaca sebelum diakhiri orang lain', function () {
    $basi = EmploymentContract::factory()->permanent()->create()->fresh();
    akhiriKontrak($basi, '2027-06-30');

    expect($basi->ended_on)->toBeNull()
        ->and(fn () => akhiriKontrak($basi, '2027-07-31'))->toThrow(ContractRejected::class, 'Kontrak ini sudah diakhiri.')
        ->and($basi->fresh()->ended_on->format('Y-m-d'))->toBe('2027-06-30');
});

it('membatalkan kontrak satu kali, lalu tanggalnya bisa dipakai kontrak pengganti', function (EmploymentContract $kontrak) {
    $this->travelTo('2027-02-03 04:05:06');
    batalkanKontrak($kontrak);

    expect(AlatUjiOrganisasi::riwayat($kontrak)[1])->toEqual(['updated', ['voided_at' => null], ['voided_at' => '2027-02-03 04:05:06']])
        ->and(kontrakPengganti($kontrak, '2027-01-01')->exists)->toBeTrue()
        ->and(fn () => batalkanKontrak($kontrak))->toThrow(ContractRejected::class, 'Kontrak ini sudah dibatalkan.')
        ->and(fn () => akhiriKontrak($kontrak, '2027-06-30'))->toThrow(ContractRejected::class, 'Kontrak ini sudah dibatalkan.')
        ->and(AlatUjiOrganisasi::riwayat($kontrak))->toHaveCount(2);
})->with('kedua jenis');

it('bisa membatalkan kontrak yang salah tanggal diakhirinya, lalu mencatatnya ulang', function () {
    $kontrak = EmploymentContract::factory()->permanent()->create();
    akhiriKontrak($kontrak, '2027-06-30');
    batalkanKontrak($kontrak);
    $ulang = kontrakPengganti($kontrak, '2027-01-01');
    akhiriKontrak($ulang, '2027-07-31');

    expect($ulang->fresh()->ended_on->format('Y-m-d'))->toBe('2027-07-31');
});

it('menolak orang kedua yang mengakhiri atau membatalkan kontrak yang sama bersamaan', function (string $pertama, string $kedua, string $pesan) {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    DB::transaction(fn () => EmploymentContract::factory()->permanent()->create());
    $perintah = [
        'akhiri' => 'app(App\Modules\Contracts\Actions\EndEmploymentContract::class)->handle(App\Modules\Contracts\Models\EmploymentContract::query()->sole(), new DateTimeImmutable("2027-06-30"));',
        'batalkan' => 'app(App\Modules\Contracts\Actions\VoidEmploymentContract::class)->handle(App\Modules\Contracts\Models\EmploymentContract::query()->sole());',
    ];

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($perintah[$pertama]), $perintah[$kedua]))->toStartWith("ContractRejected 0 {$pesan}");
})->with([
    ['akhiri', 'akhiri', 'Kontrak ini sudah diakhiri.'],
    ['batalkan', 'batalkan', 'Kontrak ini sudah dibatalkan.'],
    ['batalkan', 'akhiri', 'Kontrak ini sudah dibatalkan.'],
]);
