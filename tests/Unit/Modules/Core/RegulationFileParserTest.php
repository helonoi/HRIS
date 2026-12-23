<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Exceptions\InvalidRegulationFile;
use App\Modules\Core\Services\RegulationFileParser;

/** @return array<string, mixed> Satu baris yang benar, dengan sebagian kolom diganti. */
function barisBerkas(array $ganti = []): array
{
    return [...[
        'kode' => 'contoh.a',
        'parameter' => 'Contoh tarif (fiktif)',
        'kategori' => null,
        'nilai' => '2.5',
        'satuan' => '%',
        'batas_bawah' => null,
        'batas_atas' => null,
        'satuan_batas' => null,
        'berlaku_sejak' => '2027-01-01',
        'berlaku_sampai' => null,
        'dasar_hukum' => 'Peraturan Contoh 1/2027',
        'sumber' => null,
        'diverifikasi_oleh' => ['pemeriksa-1'],
        'tanggal_verifikasi' => '2027-01-05',
    ], ...$ganti];
}

/** @return array<string, mixed> */
function masaBerkas(string $kode, string $sejak, ?string $sampai): array
{
    return barisBerkas(['kode' => $kode, 'berlaku_sejak' => $sejak, 'berlaku_sampai' => $sampai]);
}

function isiBerkas(array $baris, array $ganti = []): string
{
    return json_encode(
        [...['skema' => 1, 'jumlah' => count($baris), 'parameter' => $baris], ...$ganti],
        JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
    );
}

/** @return list<string> Kosong bila file diterima. */
function masalahBerkas(string $json): array
{
    try {
        new RegulationFileParser()->parse($json);
    } catch (InvalidRegulationFile $galat) {
        return $galat->problems;
    }

    return [];
}

describe('file yang diterima', function () {
    it('mengembalikan semua baris dalam urutan file', function () {
        $baris = [
            masaBerkas('contoh.b', '2028-01-01', null),
            masaBerkas('contoh.a', '2027-01-01', null),
            // Kode angka menjadi int bila dipakai sebagai key array.
            masaBerkas('10', '2027-01-01', null),
            masaBerkas('0', '2027-01-01', null),
            // Berurutan tanpa jeda, dan berlaku satu hari.
            masaBerkas('contoh.b', '2027-12-31', '2027-12-31'),
            masaBerkas('contoh.b', '2027-01-01', '2027-12-30'),
        ];

        $hasil = new RegulationFileParser()->parse(isiBerkas($baris));

        expect(array_map(get_object_vars(...), $hasil))->toBe($baris);
    });
});

describe('bentuk luar yang ditolak', function () {
    it('menolak JSON rusak', function (string $json) {
        expect(masalahBerkas($json))->toHaveCount(1)
            ->and(masalahBerkas($json)[0])->toStartWith('file bukan JSON yang sah: ');
    })->with(['kosong' => '', 'terpotong' => '{"skema": 1', 'UTF-8 rusak' => "{\"skema\": \"\xFF\"}"]);

    it('menolak bentuk luar yang bukan objek berisi', function (string $json) {
        expect(masalahBerkas($json))->toBe(["file harus berupa objek berisi 'skema', 'jumlah', dan 'parameter'"]);
    })->with(['null', '1', '"teks"', '[]', '[{"skema": 1}]', '{}']);

    it('menolak bagian luar yang salah', function (array $ganti, string $masalah) {
        expect(masalahBerkas(isiBerkas([barisBerkas()], $ganti)))->toBe([$masalah]);
    })->with([
        'skema teks' => [['skema' => '1'], "'skema' harus angka bulat 1"],
        'skema desimal' => [['skema' => 1.0], "'skema' harus angka bulat 1"],
        'skema lain' => [['skema' => 2], "'skema' harus angka bulat 1"],
        'skema null' => [['skema' => null], "'skema' harus angka bulat 1"],
        'jumlah teks' => [['jumlah' => '1'], "'jumlah' harus angka bulat"],
        'jumlah desimal' => [['jumlah' => 1.0], "'jumlah' harus angka bulat"],
        'jumlah null' => [['jumlah' => null], "'jumlah' harus angka bulat"],
        'jumlah beda' => [['jumlah' => 2], "'jumlah' berisi 2, tetapi banyaknya baris 1"],
        'parameter null' => [['parameter' => null], "'parameter' harus daftar baris"],
        'parameter objek' => [['parameter' => barisBerkas()], "'parameter' harus daftar baris"],
        'parameter kosong' => [['jumlah' => 0, 'parameter' => []], "'parameter' kosong, file harus berisi paling sedikit satu baris"],
    ]);

    it('melaporkan bagian luar yang tidak ada', function () {
        expect(masalahBerkas('{"lain": 1}'))
            ->toBe(["'skema' tidak ada", "'jumlah' tidak ada", "'parameter' tidak ada"]);
    });
});

describe('baris yang ditolak', function () {
    it('mengumpulkan masalah bagian luar dan semua baris, dengan nomor barisnya', function () {
        $tanpaKode = barisBerkas();
        unset($tanpaKode['kode']);
        $baris = [barisBerkas(['nilai' => 2.5, 'satuan' => null]), barisBerkas(['kode' => 'contoh.b']), $tanpaKode, 'teks'];

        expect(masalahBerkas(isiBerkas($baris, ['skema' => 2, 'jumlah' => 9])))->toBe([
            "'skema' harus angka bulat 1",
            "'jumlah' berisi 9, tetapi banyaknya baris 4",
            "baris 1: contoh.a: kolom 'nilai' harus teks desimal, misalnya \"2.5\"",
            "baris 1: contoh.a: kolom 'satuan' kosong",
            "baris 3: (baris tanpa kode): kolom 'kode' tidak ada",
            'baris 4: (baris tanpa kode): baris harus berupa objek dengan 14 kolom',
        ]);
    });

    it('memuat semua masalah di pesan exception', function () {
        expect(fn () => new RegulationFileParser()->parse('{"skema": 1}'))->toThrow(
            InvalidRegulationFile::class,
            "File parameter regulasi ditolak, 2 masalah:\n- 'jumlah' tidak ada\n- 'parameter' tidak ada",
        );
    });

    it('tidak membandingkan baris rusak dengan baris lain', function () {
        $baris = [barisBerkas(), barisBerkas(['nilai' => null]), barisBerkas(['kode' => 'contoh.A', 'nilai' => null])];

        expect(masalahBerkas(isiBerkas($baris)))
            ->toBe(["baris 2: contoh.a: kolom 'nilai' kosong", "baris 3: contoh.A: kolom 'nilai' kosong"]);
    });
});

describe('masa berlaku bertumpuk', function () {
    it('ditolak, juga bila urutan barisnya dibalik', function (string $kode, string $sejak, ?string $sampai) {
        $baris = [masaBerkas($kode, '2027-01-01', '2027-06-30'), masaBerkas($kode, $sejak, $sampai)];

        expect(masalahBerkas(isiBerkas($baris)))
            ->toBe(["baris 1 dan 2: {$kode}: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak {$sejak})"])
            ->and(masalahBerkas(isiBerkas(array_reverse($baris))))
            ->toBe(["baris 2 dan 1: {$kode}: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak {$sejak})"]);
    })->with([
        'satu hari' => ['contoh.a', '2027-06-30', null],
        'kode angka' => ['10', '2027-06-30', '2027-12-31'],
    ]);

    it('ditolak bila tanggal mulainya sama', function () {
        expect(masalahBerkas(isiBerkas([barisBerkas(), barisBerkas()])))
            ->toBe(['baris 1 dan 2: contoh.a: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak 2027-01-01)']);
    });

    it('ditemukan juga di antara baris yang tidak bersebelahan', function (?string $sampai) {
        $baris = [
            masaBerkas('contoh.a', '2027-05-01', '2027-05-31'),
            masaBerkas('contoh.a', '2027-01-01', $sampai),
            masaBerkas('contoh.a', '2027-02-01', '2027-02-28'),
        ];

        expect(masalahBerkas(isiBerkas($baris)))->toBe([
            'baris 2 dan 3: contoh.a: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak 2027-02-01)',
            'baris 2 dan 1: contoh.a: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak 2027-05-01)',
        ]);
    })->with(['tanpa akhir' => [null], 'berakhir di hari mulai baris terakhir' => ['2027-05-01']]);
});

it('menolak kode yang hanya berbeda huruf besar dan kecil', function (string $satu, string $dua) {
    $baris = [
        masaBerkas($satu, '2027-01-01', '2027-12-31'),
        masaBerkas('contoh.lain', '2027-01-01', null),
        masaBerkas($dua, '2028-01-01', '2028-12-31'),
        masaBerkas($satu, '2029-01-01', null),
    ];

    expect(masalahBerkas(isiBerkas($baris)))
        ->toBe(["baris 1 ({$satu}), baris 3 ({$dua}), baris 4 ({$satu}): kode hanya berbeda huruf besar dan kecil"]);
})->with(['ASCII' => ['contoh.A', 'contoh.a'], 'beraksen' => ['contoh.É', 'contoh.é'], 'sigma akhir' => ['contoh.ΟΣ', 'contoh.ος']]);

describe('jumlah kunci di teks JSON', function () {
    it('menolak kunci ganda, kunci tak dikenal, dan parameter yang bukan daftar', function (string $cari, string $ganti, int $jumlah) {
        $json = isiBerkas([barisBerkas(), barisBerkas(['kode' => 'contoh.b'])]);
        $rusak = substr_replace($json, $ganti, (int) strpos($json, $cari), strlen($cari));

        expect($json)->toContain($cari)
            ->and(masalahBerkas($json))->toBe([])
            ->and(masalahBerkas($rusak))->toBe([
                "file berisi {$jumlah} kunci, seharusnya 31. Kemungkinan ada kunci ganda, kunci tak dikenal, "
                ."atau 'parameter' yang bukan daftar",
            ]);
    })->with([
        'ganda di baris' => ['"nilai":', '"nilai":"9.5","nilai":', 32],
        'ganda di baris, yang pertama di-escape' => ['"nilai":', '"nila\u0069":"9.5","nilai":', 32],
        'ganda di baris, yang kedua di-escape' => ['"nilai":', '"nilai":"9.5","nila\u0069":', 32],
        'ganda di baris, dengan spasi sebelum titik dua' => ['"nilai":', "\"nilai\" \r\n\t: \"9.5\", \"nilai\" :", 32],
        'ganda di luar' => ['"skema":', '"skema":2,"skema":', 32],
        'ganda di luar, di-escape' => ['"skema":', '"skem\u0061":2,"skema":', 32],
        'daftar parameter ganda' => ['"parameter":[', '"parameter":[{"kode":"contoh.c"}],"parameter":[', 33],
        'tak dikenal di luar' => ['"skema":', '"catatan":"contoh","skema":', 32],
    ]);

    it('menolak parameter berbentuk objek yang kuncinya berurutan', function () {
        $json = isiBerkas([barisBerkas()], ['parameter' => (object) [barisBerkas()]]);

        expect($json)->toContain('"parameter":{"0":{')
            ->and(masalahBerkas($json))->toHaveCount(1)
            ->and(masalahBerkas($json)[0])->toStartWith('file berisi 18 kunci, seharusnya 17. ');
    });

    it('tidak menghitung isi teks sebagai kunci', function (string $teks) {
        $baris = barisBerkas(['dasar_hukum' => $teks, 'diverifikasi_oleh' => [$teks, 'pemeriksa-2']]);

        expect(masalahBerkas(isiBerkas([$baris])))->toBe([])
            ->and(masalahBerkas(json_encode(
                ['skema' => 1, 'jumlah' => 1, 'parameter' => [$baris]],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )))->toBe([]);
    })->with([
        'kutip dan titik dua' => 'Pasal "1": ayat (2)',
        'garis miring terbalik di akhir' => 'contoh\\',
        'garis miring terbalik sebelum kutip' => 'contoh\\": \\\\": "nilai": ',
        'titik dua di awal' => ': "contoh"',
        'baris baru' => "Pasal \"1\"\n: ayat (2)",
    ]);

    it('tidak menambah masalah turunan bila sudah ada masalah lain', function (array $baris, array $ganti, string $masalah) {
        $json = str_replace('"skema":', '"catatan":"contoh","skema":', isiBerkas($baris, $ganti));

        expect(masalahBerkas($json))->toBe([$masalah]);
    })->with([
        'bagian luar' => [[barisBerkas()], ['jumlah' => 2], "'jumlah' berisi 2, tetapi banyaknya baris 1"],
        'isi baris' => [[barisBerkas(['nilai' => null])], [], "baris 1: contoh.a: kolom 'nilai' kosong"],
        'kolom tak dikenal' => [[barisBerkas(['catatan' => 'contoh'])], [], "baris 1: contoh.a: kolom 'catatan' tidak dikenal"],
        'antarbaris' => [
            [barisBerkas(), barisBerkas()],
            [],
            'baris 1 dan 2: contoh.a: masa berlaku bertumpuk (sejak 2027-01-01 dan sejak 2027-01-01)',
        ],
    ]);

    it('menolak file bila kuncinya tidak bisa dihitung', function () {
        $json = isiBerkas([barisBerkas(['sumber' => str_repeat('"a', 5000)])]);
        expect(masalahBerkas($json))->toBe([]);

        // Batas PCRE diturunkan supaya preg_match_all() mengembalikan false tanpa file raksasa.
        $batas = (string) ini_set('pcre.backtrack_limit', '1000');

        try {
            $masalah = masalahBerkas($json);
        } finally {
            ini_set('pcre.backtrack_limit', $batas);
        }

        expect($masalah)->toBe(['jumlah kunci di file tidak bisa dihitung: Backtrack limit exhausted']);
    });
});
