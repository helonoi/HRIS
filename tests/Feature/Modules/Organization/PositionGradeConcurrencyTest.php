<?php

use App\Modules\Organization\Actions\CorrectPositionGrade;
use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/*
 * Dua orang yang menyimpan bersamaan, dengan dua proses PHP dan dua koneksi database sungguhan.
 */

/** Hasil $orangKedua, yang dijalankan proses lain selama transaksi $orangPertama belum selesai. */
function hasilGolonganBersamaan(Closure $orangPertama, string $orangKedua): string
{
    $awal = 'require "vendor/autoload.php"; (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();';
    $lain = null;

    DB::transaction(function () use ($orangPertama, $orangKedua, $awal, &$lain) {
        $orangPertama();
        $lain = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([PHP_BINARY, '-r',
            "{$awal} try { {$orangKedua} echo 'DITERIMA'; } catch (Throwable \$e) { echo class_basename(\$e), ' ', \$e->getCode(), ' ', \$e->getMessage(); }"]);

        // Kalau proses lain tidak pernah menunggu, keduanya tidak benar-benar bersamaan dan tesnya tidak membuktikan apa pun.
        $menunggu = fn (): bool => DB::table('pg_locks')->whereRaw('not granted and pg_backend_pid() = any(pg_blocking_pids(pid))')->exists();
        for ($i = 0; $i < 600 && $lain->running() && ! $menunggu(); $i++) {
            Sleep::for(50)->milliseconds();
        }
        expect($menunggu())->toBeTrue($lain->latestOutput().$lain->latestErrorOutput());
    });

    return $lain->wait()->output();
}

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    // Satu transaksi, karena jabatan tanpa golongan ditolak saat commit.
    $awal = DB::transaction(fn (): PositionGrade => PositionGrade::factory()->create());
    [$this->jabatan, $this->golongan] = [$awal->position, $awal->jobGrade];
});

it('menolak perubahan golongan kedua di tanggal yang sama bila dua orang menyimpan bersamaan', function () {
    $hasil = hasilGolonganBersamaan(
        fn () => app(SetPositionGrade::class)->handle($this->jabatan, $this->golongan, new DateTimeImmutable('2027-02-01')),
        "app(App\Modules\Organization\Actions\SetPositionGrade::class)->handle(App\Modules\Organization\Models\Position::sole(),
            App\Modules\Organization\Models\JobGrade::sole(), new DateTimeImmutable('2027-02-01'));",
    );

    expect($hasil)->toStartWith('GradeRejected 0 Golongan jabatan ini sudah diubah pada tanggal yang sama.')
        ->and(PositionGrade::query()->orderBy('id')->get()->map(fn (PositionGrade $g): string => $g->effective_from->format('Y-m-d'))->all())
        ->toBe(['2027-01-01', '2027-02-01']);
});

it('menyisakan satu golongan bila dua orang masing-masing membatalkan baris yang berbeda lewat SQL', function () {
    app(SetPositionGrade::class)->handle($this->jabatan, $this->golongan, new DateTimeImmutable('2027-02-01'));
    $batalkan = "update position_grades set voided_at = now() where effective_from = '%s'";

    $hasil = hasilGolonganBersamaan(function () use ($batalkan) {
        DB::update(sprintf($batalkan, '2027-01-01'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }, 'DB::update("'.sprintf($batalkan, '2027-02-01').'");');

    expect($hasil)->toContain('23514')->not->toContain('DITERIMA')
        ->and(PositionGrade::query()->whereNull('voided_at')->count())->toBe(1);
});

it('menolak koreksi kedua atas baris yang sama bila dua orang mengoreksi bersamaan', function () {
    $salah = PositionGrade::query()->sole();
    $hasil = hasilGolonganBersamaan(
        fn () => app(CorrectPositionGrade::class)->handle($salah, $this->golongan, new DateTimeImmutable('2027-01-15')),
        "app(App\Modules\Organization\Actions\CorrectPositionGrade::class)->handle(App\Modules\Organization\Models\PositionGrade::sole(),
            App\Modules\Organization\Models\JobGrade::sole(), new DateTimeImmutable('2027-01-20'));",
    );

    expect($hasil)->toStartWith('GradeRejected 0 Golongan ini sudah dikoreksi orang lain.')
        ->and(DB::table('position_grades')->orderBy('id')->pluck('effective_from')->all())->toBe(['2027-01-01', '2027-01-15'])
        ->and(DB::table('position_grades')->whereNull('voided_at')->pluck('effective_from')->all())->toBe(['2027-01-15']);
});
