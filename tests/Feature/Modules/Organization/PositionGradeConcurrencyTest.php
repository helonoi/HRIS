<?php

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
    $awal = PositionGrade::factory()->create();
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
