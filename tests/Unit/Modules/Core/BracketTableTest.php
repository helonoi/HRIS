<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Contracts\RegulationBracket;
use App\Modules\Core\Contracts\RegulationBracketCalculation;
use App\Modules\Core\Contracts\RegulationBracketFailed;
use App\Modules\Core\Contracts\RegulationBracketPortion;
use App\Modules\Core\Contracts\RegulationParameterEntry;
use App\Modules\Core\Services\BracketTable;
use App\Modules\Core\ValueObjects\Rupiah;
use Brick\Math\BigDecimal;

/** Isi lapis: [batas bawah, batas atas, tarif], lalu kolom lain yang diganti menurut nama. */
function lapisFiktif(int $nomor, array $isi): RegulationParameterEntry
{
    $tanggal = new DateTimeImmutable('2027-01-01 UTC');

    return new RegulationParameterEntry(...[
        'code' => "contoh.tabel.{$nomor}",
        'name' => null,
        'category' => null,
        'value' => BigDecimal::of($isi[2]),
        'unit' => '%',
        'lowerBound' => BigDecimal::ofNullable($isi[0]),
        'upperBound' => BigDecimal::ofNullable($isi[1]),
        'boundUnit' => 'Rp per bulan',
        'legalBasis' => "Peraturan Contoh 1/2027, lapis {$nomor}",
        'source' => null,
        'effectiveFrom' => $tanggal,
        'effectiveUntil' => null,
        'verifiedAt' => $tanggal,
        ...array_diff_key($isi, [true, true, true]),
    ]);
}

function tabelFiktif(array ...$lapis): BracketTable
{
    return BracketTable::fromEntries('contoh.tabel', '2027-01-01', array_map(lapisFiktif(...), range(1, count($lapis)), $lapis));
}

/** Dua lapis dari contoh di issue #23, ditambah lapis teratas tanpa batas atas. */
function tabelTigaLapis(): BracketTable
{
    return tabelFiktif(['0', '100', '10'], ['101', '300', '20'], ['301', null, '32.5']);
}

/** Sebagai teks, karena toEqual() membandingkan teks angka sebagai float. */
function rincianLapis(RegulationBracketCalculation $hitungan): array
{
    return array_map(
        fn (RegulationBracketPortion $bagian): array => [$bagian->bracket->code, $bagian->amount->toInt(), (string) $bagian->result],
        $hitungan->portions,
    );
}

it('memilih lapis yang memuat nominal, di setiap batasnya', function (int $nominal, string $kode) {
    expect(tabelTigaLapis()->bracketFor(Rupiah::of($nominal), 'Rp per bulan')->code)->toBe($kode);
})->with([
    'nol' => [0, 'contoh.tabel.1'],
    'di dalam lapis pertama' => [50, 'contoh.tabel.1'],
    'tepat di batas atas lapis pertama' => [100, 'contoh.tabel.1'],
    'satu rupiah di atasnya' => [101, 'contoh.tabel.2'],
    'tepat di batas atas lapis kedua' => [300, 'contoh.tabel.2'],
    'batas bawah lapis teratas' => [301, 'contoh.tabel.3'],
    'jauh di lapis teratas' => [PHP_INT_MAX, 'contoh.tabel.3'],
]);

it('mengembalikan isi lapis', function () {
    $lapis = tabelTigaLapis()->bracketFor(Rupiah::of(250), 'Rp per bulan');

    expect($lapis)->toBeInstanceOf(RegulationBracket::class)
        ->and([(string) $lapis->rate, (string) $lapis->lowerBound, (string) $lapis->upperBound])->toBe(['20', '101', '300'])
        ->and([$lapis->boundUnit, $lapis->legalBasis])->toBe(['Rp per bulan', 'Peraturan Contoh 1/2027, lapis 2'])
        ->and(tabelTigaLapis()->bracketFor(Rupiah::of(301), 'Rp per bulan')->upperBound)->toBeNull();
});

it('mengurutkan lapis menurut batas bawah, bukan menurut kode atau urutan baris', function () {
    // Dibandingkan sebagai teks, "1001" lebih kecil dari "101".
    $tabel = tabelFiktif(['1001', null, '30'], ['101', '1000', '20'], ['0', '100', '10']);

    expect($tabel->bracketFor(Rupiah::of(0), 'Rp per bulan')->code)->toBe('contoh.tabel.3')
        ->and($tabel->bracketFor(Rupiah::of(1000), 'Rp per bulan')->code)->toBe('contoh.tabel.2')
        ->and($tabel->bracketFor(Rupiah::of(1001), 'Rp per bulan')->code)->toBe('contoh.tabel.1')
        ->and(array_column(rincianLapis($tabel->calculate(Rupiah::of(1001), 'Rp per bulan')), 0))
        ->toBe(['contoh.tabel.3', 'contoh.tabel.2', 'contoh.tabel.1']);
});

it('menghitung tiap lapis hanya atas bagian nominalnya, tanpa pembulatan', function (int $nominal, string $total, array $rincian) {
    $hitungan = tabelTigaLapis()->calculate(Rupiah::of($nominal), 'Rp per bulan');

    expect($hitungan->total->isEqualTo($total))->toBeTrue("Total {$hitungan->total}, seharusnya {$total}.")
        ->and(array_map(fn (array $bagian): array => [$bagian[0], $bagian[1]], rincianLapis($hitungan)))->toBe($rincian);

    // Bagian-bagiannya harus habis menjadi nominal dan total semula.
    expect(Rupiah::sum(...array_column($hitungan->portions, 'amount'))->toInt())->toBe($nominal)
        ->and(BigDecimal::sum(...array_column($hitungan->portions, 'result'))->isEqualTo($hitungan->total))->toBeTrue();
})->with([
    'nol' => [0, '0', [['contoh.tabel.1', 0]]],
    'satu rupiah' => [1, '0.1', [['contoh.tabel.1', 1]]],
    'tepat di batas atas lapis pertama: 100 x 10%' => [100, '10', [['contoh.tabel.1', 100]]],
    'satu rupiah di atasnya: 10 + 1 x 20%' => [101, '10.2', [['contoh.tabel.1', 100], ['contoh.tabel.2', 1]]],
    'contoh di issue: 100 x 10% + 150 x 20%' => [250, '40', [['contoh.tabel.1', 100], ['contoh.tabel.2', 150]]],
    'tepat di batas atas lapis kedua: 10 + 200 x 20%' => [300, '50', [['contoh.tabel.1', 100], ['contoh.tabel.2', 200]]],
    'lapis teratas: 50 + 1 x 32,5%' => [301, '50.325', [['contoh.tabel.1', 100], ['contoh.tabel.2', 200], ['contoh.tabel.3', 1]]],
]);

it('menghitung nominal dan tarif panjang tanpa kehilangan angka', function () {
    // 9223372036854775807 x 0,1234567890123456789%. Dengan float, angka sesudah yang ke-16 hilang.
    $hitungan = tabelFiktif(['0', null, '0.1234567890123456789'])->calculate(Rupiah::of(PHP_INT_MAX), 'Rp per bulan');

    expect((string) $hitungan->total)->toBe('11386878955363490.699893517510447103723');
});

it('menolak bentuk tabel yang rusak', function (string $masalah, array ...$lapis) {
    $galat = null;

    try {
        $lapis === [] ? BracketTable::fromEntries('contoh.tabel', '2027-01-01', []) : tabelFiktif(...$lapis);
    } catch (RegulationBracketFailed $galat) {
    }

    expect($galat?->getMessage())->toBe("Tabel lapis \"contoh.tabel\" pada 2027-01-01: {$masalah}.")
        ->and([$galat->table, $galat->date])->toBe(['contoh.tabel', '2027-01-01']);
})->with([
    'kosong' => ['tidak ada lapis yang berlaku'],
    'lapis tanpa batas bawah' => ['contoh.tabel.2 tanpa batas_bawah', ['0', '100', '10'], [null, '300', '20']],
    'tidak mulai dari nol' => ['lapis pertama, contoh.tabel.1, tidak mulai dari 0', ['1', '100', '10'], ['101', null, '20']],
    'mulai dari bawah nol' => ['lapis pertama, contoh.tabel.1, tidak mulai dari 0', ['-1', '100', '10'], ['101', null, '20']],
    'celah' => ['ada celah antara contoh.tabel.1 dan contoh.tabel.2', ['0', '100', '10'], ['102', null, '20']],
    'tumpang tindih satu rupiah' => ['contoh.tabel.1 dan contoh.tabel.2 tumpang tindih', ['0', '100', '10'], ['100', null, '20']],
    'batas bawah kembar' => ['contoh.tabel.1 dan contoh.tabel.2 tumpang tindih', ['0', '100', '10'], ['0', '100', '20']],
    'lapis tanpa batas atas di tengah' => ['contoh.tabel.1 dan contoh.tabel.2 tumpang tindih', ['0', null, '10'], ['101', null, '20']],
    'satuan batas berbeda' => ['satuan_batas kosong atau tidak sama antar lapis', ['0', '100', '10'], ['101', null, '20', 'boundUnit' => 'Rp per tahun']],
    'satuan batas sebagian kosong' => ['satuan_batas kosong atau tidak sama antar lapis', ['0', '100', '10'], ['101', null, '20', 'boundUnit' => null]],
    'satuan batas semua kosong' => ['satuan_batas kosong atau tidak sama antar lapis', ['0', null, '10', 'boundUnit' => null]],
    'tarif bukan persen' => ['satuan contoh.tabel.2 bukan %', ['0', '100', '10'], ['101', null, '20', 'unit' => 'Rp']],
    'batas bawah berpecahan' => ['batas contoh.tabel.2 bukan rupiah bulat', ['0', '100', '10'], ['100.5', null, '20']],
    'batas atas berpecahan' => ['batas contoh.tabel.1 bukan rupiah bulat', ['0', '100.5', '10'], ['101.5', null, '20']],
]);

it('menerima batas bulat yang ditulis dengan nol di belakang koma', function () {
    expect(tabelFiktif(['0.00', '100.00', '10'], ['101.0', null, '20'])->bracketFor(Rupiah::of(101), 'Rp per bulan')->code)
        ->toBe('contoh.tabel.2');
});

it('menerima nominal tepat di batas atas lapis teratas', function () {
    $tabel = tabelFiktif(['0', '100', '10'], ['101', '300', '20']);

    expect($tabel->bracketFor(Rupiah::of(300), 'Rp per bulan')->code)->toBe('contoh.tabel.2')
        ->and($tabel->calculate(Rupiah::of(300), 'Rp per bulan')->total->isEqualTo(50))->toBeTrue();
});

it('menolak permintaan yang tidak bisa dijawab, tanpa menulis nominalnya di pesan', function (string $method, int $nominal, string $satuan, string $masalah) {
    $tabel = tabelFiktif(['0', '100', '10'], ['101', '300', '20']);

    expect(fn () => $tabel->{$method}(Rupiah::of($nominal), $satuan))->toThrow(
        fn (RegulationBracketFailed $galat) => expect($galat->getMessage())
            ->toBe("Tabel lapis \"contoh.tabel\" pada 2027-01-01: {$masalah}."),
    );
})->with(['bracketFor', 'calculate'])->with([
    'nominal negatif' => [-1, 'Rp per bulan', 'nominalnya negatif'],
    // Tabel yang lapis teratasnya punya batas tetap sah, tetapi tidak menjawab nominal di atasnya.
    'satu rupiah di atas lapis teratas' => [301, 'Rp per bulan', 'nominalnya di atas lapis teratas'],
    'satuan batas salah' => [250, 'Rp per tahun', 'satuan batasnya "Rp per bulan", bukan "Rp per tahun"'],
    'satuan batas beda huruf' => [250, 'rp per bulan', 'satuan batasnya "Rp per bulan", bukan "rp per bulan"'],
]);
