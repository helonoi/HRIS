<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Actions\ImportRegulationParameters;
use App\Modules\Core\Contracts\RegulationBracketFailed;
use App\Modules\Core\Contracts\RegulationBrackets;
use App\Modules\Core\Services\DatabaseRegulationBrackets;
use App\Modules\Core\ValueObjects\Rupiah;
use Illuminate\Support\Facades\DB;

const FIXTURE_TABEL_LAPIS = __DIR__.'/../../../Fixtures/regulasi-fiktif/tabel_lapis.json';

/** Mengimpor fixture lewat Action impor, setelah barisnya diubah $ubah. */
function imporTabelLapis(?Closure $ubah = null): void
{
    $baris = json_decode((string) file_get_contents(FIXTURE_TABEL_LAPIS), true)['parameter'];
    $baris = $ubah === null ? $baris : array_values($ubah($baris));
    $jalur = (string) tempnam(sys_get_temp_dir(), 'tabel-lapis-');

    try {
        file_put_contents($jalur, json_encode(['skema' => 1, 'jumlah' => count($baris), 'parameter' => $baris], JSON_THROW_ON_ERROR));
        app(ImportRegulationParameters::class)->handle($jalur);
    } finally {
        unlink($jalur);
    }
}

/** @return array{string, string, string} Kode, tarif, dan dasar hukum lapisnya. */
function lapisUntuk(int $nominal, string $tanggal, string $tabel = 'contoh.tabel_a'): array
{
    $lapis = app(RegulationBrackets::class)->bracketFor($tabel, Rupiah::of($nominal), new DateTimeImmutable($tanggal), 'Rp per bulan');

    return [$lapis->code, (string) $lapis->rate, $lapis->legalBasis];
}

function totalBerlapis(int $nominal, string $tanggal): string
{
    $hitungan = app(RegulationBrackets::class)
        ->calculateByBracket('contoh.tabel_a', Rupiah::of($nominal), new DateTimeImmutable($tanggal), 'Rp per bulan');

    return (string) $hitungan->total->strippedOfTrailingZeros();
}

beforeEach(fn () => imporTabelLapis());

it('diterima lewat constructor tanpa pendaftaran di provider', function () {
    expect(app()->bound(RegulationBrackets::class))->toBeFalse()
        ->and(app(RegulationBrackets::class))->toBeInstanceOf(DatabaseRegulationBrackets::class);
});

it('membaca versi tabel yang berlaku pada tanggalnya', function (int $nominal, string $tanggal, array $lapis, string $total) {
    expect(lapisUntuk($nominal, $tanggal))->toBe($lapis)->and(totalBerlapis($nominal, $tanggal))->toBe($total);
})->with([
    'versi lama, hari pertama' => [150, '2027-01-01', ['contoh.tabel_a.02', '20', 'Peraturan Contoh 4/2027'], '20'],
    'versi lama, hari terakhir' => [150, '2027-12-31', ['contoh.tabel_a.02', '20', 'Peraturan Contoh 4/2027'], '20'],
    'versi baru, hari pertama' => [150, '2028-01-01', ['contoh.tabel_a.01', '5', 'Peraturan Contoh 5/2028'], '7.5'],
    'versi baru, lapis tanpa batas atas' => [301, '2028-01-01', ['contoh.tabel_a.02', '12.5', 'Peraturan Contoh 5/2028'], '22.625'],
]);

it('menolak nominal di luar tabel lama yang baru muat di tabel baru', function () {
    expect(fn () => lapisUntuk(301, '2027-12-31'))->toThrow(RegulationBracketFailed::class, 'nominalnya di atas lapis teratas');
});

it('menyebut tabel dan tanggal bila tabelnya tidak ada', function (string $tabel, string $tanggal, string $tercetak) {
    foreach (['bracketFor', 'calculateByBracket'] as $method) {
        expect(fn () => app(RegulationBrackets::class)->{$method}($tabel, Rupiah::of(1), new DateTimeImmutable($tanggal), 'Rp per bulan'))
            ->toThrow(RegulationBracketFailed::class, "Tabel lapis {$tercetak} pada {$tanggal}: tidak ada lapis yang berlaku.");
    }
})->with([
    'nama salah' => ['contoh.tidak_ada', '2027-01-01', '"contoh.tidak_ada"'],
    'belum berlaku' => ['contoh.tabel_a', '2026-12-31', '"contoh.tabel_a"'],
    'kosong' => ['', '2027-01-01', '""'],
    'awalan tabel, bukan tabelnya' => ['contoh', '2027-01-01', '"contoh"'],
    'kode lapis, bukan tabelnya' => ['contoh.tabel_a.01', '2027-01-01', '"contoh.tabel_a.01"'],
    'pola SQL' => ['contoh.%', '2027-01-01', '"contoh.%"'],
    'pola regex' => ['contoh.tabel.a', '2027-01-01', '"contoh.tabel.a"'],
    'NUL di akhir' => ["contoh.tabel_a\0", '2027-01-01', '"contoh.tabel_a\u0000"'],
]);

it('hanya membaca lapis milik tabelnya, bukan kode yang mirip', function () {
    // Bila salah satu ikut terbaca, tabelnya tumpang tindih dan gagal, atau tarifnya menjadi 99.
    expect(lapisUntuk(0, '2027-01-01'))->toBe(['contoh.tabel_a.01', '10', 'Peraturan Contoh 4/2027'])
        ->and(lapisUntuk(0, '2027-01-01', 'contoh.tabelXa')[1])->toBe('99')
        ->and(lapisUntuk(0, '2027-01-01', 'contoh.tabel_a.khusus')[1])->toBe('99');
});

it('memeriksa bentuk tabel setiap kali dibaca', function () {
    // Versi baru kehilangan lapis pertamanya. Versi lama tetap bisa dibaca.
    imporTabelLapis(fn (array $baris): array => array_filter($baris, fn (array $kolom): bool => $kolom['nilai'] !== '5'));

    expect(lapisUntuk(150, '2027-12-31')[1])->toBe('20')
        ->and(fn () => lapisUntuk(250, '2028-01-01'))
        ->toThrow(RegulationBracketFailed::class, 'Tabel lapis "contoh.tabel_a" pada 2028-01-01: lapis pertama, contoh.tabel_a.02, tidak mulai dari 0.');
});

it('menolak tabel yang tercampur dua versi', function () {
    // Lapis 02 yang lama masih berlaku saat lapis 01 yang baru sudah mulai.
    imporTabelLapis(fn (array $baris): array => array_map(fn (array $kolom): array => match ([$kolom['kode'], $kolom['berlaku_sejak']]) {
        ['contoh.tabel_a.02', '2027-01-01'] => [...$kolom, 'berlaku_sampai' => '2028-01-31'],
        ['contoh.tabel_a.02', '2028-01-01'] => [...$kolom, 'berlaku_sejak' => '2028-02-01'],
        default => $kolom,
    }, $baris));

    expect(fn () => lapisUntuk(50, '2028-01-31'))->toThrow(RegulationBracketFailed::class, 'tumpang tindih')
        ->and(lapisUntuk(50, '2028-02-01')[1])->toBe('5');
});

it('langsung memakai nilai baru setelah impor ulang', function () {
    $layanan = app(RegulationBrackets::class);
    $tarif = fn (): string => (string) $layanan->bracketFor('contoh.tabel_a', Rupiah::of(50), new DateTimeImmutable('2027-01-01'), 'Rp per bulan')->rate;
    $lama = $tarif();

    imporTabelLapis(fn (array $baris): array => array_map(
        fn (array $kolom): array => $kolom['nilai'] === '10' ? [...$kolom, 'nilai' => '11.25'] : $kolom,
        $baris,
    ));

    expect([$lama, $tarif()])->toBe(['10', '11.25']);
});

it('menolak tanggal yang membawa jam sebelum menyentuh database', function (string $method) {
    DB::enableQueryLog();

    expect(fn () => app(RegulationBrackets::class)->{$method}('contoh.tabel_a', Rupiah::of(1), new DateTimeImmutable('2027-01-01 07:00:00 Asia/Jakarta'), 'Rp per bulan'))
        ->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam')
        ->and(DB::getQueryLog())->toBe([]);
})->with(['bracketFor', 'calculateByBracket']);
