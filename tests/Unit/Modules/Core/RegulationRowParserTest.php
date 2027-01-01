<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Services\RegulationRow;
use App\Modules\Core\Services\RegulationRowParser;

/** @return array<string, mixed> Baris contoh README bagian "Bentuk file data", dengan sebagian kolom diganti. */
function barisContoh(array $ganti = []): array
{
    return [...[
        'kode' => 'contoh.tarif',
        'parameter' => 'Contoh tarif (fiktif)',
        'kategori' => 'PPh 21',
        'nilai' => '2.5',
        'satuan' => '%',
        'batas_bawah' => null,
        'batas_atas' => null,
        'satuan_batas' => null,
        'berlaku_sejak' => '2027-01-01',
        'berlaku_sampai' => null,
        'dasar_hukum' => 'Peraturan Contoh 1/2027',
        'sumber' => 'https://example.com/peraturan',
        'diverifikasi_oleh' => ['00000000-0000-0000-0000-000000000001'],
        'tanggal_verifikasi' => '2027-01-05',
    ], ...$ganti];
}

function periksaBaris(mixed $baris): RegulationRow|array
{
    return new RegulationRowParser()->parse($baris);
}

describe('baris yang diterima', function () {
    it('mengembalikan isi baris contoh README apa adanya', function () {
        $hasil = periksaBaris(barisContoh());

        expect($hasil)->toBeInstanceOf(RegulationRow::class)
            ->and(get_object_vars($hasil))->toBe(barisContoh());
    });

    it('menerima nilai sah yang mudah keliru ditolak', function (array $ganti) {
        $hasil = periksaBaris(barisContoh($ganti));

        expect($hasil)->toBeInstanceOf(RegulationRow::class)
            ->and(get_object_vars($hasil))->toBe(barisContoh($ganti));
    })->with([
        'nilai nol' => [['nilai' => '0']],
        'nilai negatif' => [['nilai' => '-1234.50']],
        'batas nol' => [['batas_bawah' => '0', 'batas_atas' => '0']],
        'batas sama besar, beda tulisan' => [['batas_bawah' => '10', 'batas_atas' => '10.00']],
        // Sebagai teks, "9" lebih besar dari "10".
        'batas dibandingkan sebagai angka' => [['batas_bawah' => '9', 'batas_atas' => '10']],
        'hanya satu batas' => [['batas_bawah' => '10']],
        'berlaku satu hari' => [['berlaku_sampai' => '2027-01-01']],
        'tanggal kabisat' => [['berlaku_sampai' => '2028-02-29']],
        'teks "0"' => [['kode' => '0', 'satuan' => '0', 'diverifikasi_oleh' => ['0']]],
        'kode dengan huruf besar dan angka' => [['kode' => 'contoh.A.01']],
        'kode dengan garis bawah' => [['kode' => 'contoh_a.b_c']],
        'kode angka tanpa titik' => [['kode' => '10']],
        'teks memuat spasi dan karakter tak terlihat' => [['satuan' => ' per bulan', 'dasar_hukum' => "Peraturan\u{A0}Contoh\u{200B} 2"]],
        'semua kolom opsional null' => [array_fill_keys(
            ['parameter', 'kategori', 'batas_bawah', 'batas_atas', 'satuan_batas', 'sumber', 'berlaku_sampai'], null,
        )],
    ]);
});

describe('baris yang ditolak', function () {
    it('menolak masukan yang bukan objek dengan satu masalah', function (mixed $masukan) {
        expect(periksaBaris($masukan))->toBe(['(baris tanpa kode): baris harus berupa objek dengan 14 kolom']);
    })->with([[null], [true], [0], [2.5], ['teks'], [[]], [['contoh.tarif', '2.5']], [new stdClass]]);

    it('menolak kolom yang kurang atau tidak dikenal', function () {
        $baris = barisContoh(['catatan' => null]) + [7 => ['a' => [1]], "x\0\n" => 1];
        unset($baris['nilai'], $baris['sumber']);

        expect(periksaBaris($baris))->toBe([
            "contoh.tarif: kolom 'nilai' tidak ada",
            "contoh.tarif: kolom 'sumber' tidak ada",
            "contoh.tarif: kolom 'catatan' tidak dikenal",
            "contoh.tarif: kolom '7' tidak dikenal",
            "contoh.tarif: kolom 'x\\000\\n' tidak dikenal",
        ]);
    });

    it('menolak kolom wajib yang kosong', function (string $kolom, mixed $kosong) {
        $nama = $kolom === 'kode' ? '(baris tanpa kode)' : 'contoh.tarif';

        expect(periksaBaris(barisContoh([$kolom => $kosong])))->toBe(["{$nama}: kolom '{$kolom}' kosong"]);
    })->with([
        'kode', 'nilai', 'satuan', 'berlaku_sejak', 'dasar_hukum', 'diverifikasi_oleh', 'tanggal_verifikasi',
    ])->with(['null' => [null], 'teks kosong' => [''], 'spasi' => [" \n\u{A0}"]]);

    it('menolak angka yang bukan teks desimal', function (string $kolom, mixed $nilai) {
        expect(periksaBaris(barisContoh([$kolom => $nilai])))
            ->toBe(["contoh.tarif: kolom '{$kolom}' harus teks desimal, misalnya \"2.5\""]);
    })->with(['nilai', 'batas_bawah', 'batas_atas'])->with([
        2.5, 2, true, [['2.5']], '1e7', '+5', '.5', '5.', '1/2', '2,5', '-', '--5', ' 5', "5\n", '٥', 'NAN',
    ]);

    it('menolak yang bukan tanggal kalender', function (string $kolom, mixed $tanggal) {
        expect(periksaBaris(barisContoh([$kolom => $tanggal])))
            ->toBe(["contoh.tarif: kolom '{$kolom}' harus tanggal kalender yang sah berbentuk YYYY-MM-DD"]);
    })->with(['berlaku_sejak', 'berlaku_sampai', 'tanggal_verifikasi'])->with([
        '2027-02-30', '2027-02-29', '2027-13-01', '2027-00-10', '0000-01-01', '2027-1-5', '27-01-05', '05-01-2027',
        '2027-01-05T00:00:00', "2027-01-05\n", 'besok', 20270105, [['2027-01-05']],
    ]);

    it('menolak urutan tanggal dan batas yang terbalik', function (array $ganti, string $masalah) {
        expect(periksaBaris(barisContoh($ganti)))->toBe(["contoh.tarif: {$masalah}"]);
    })->with([
        [['berlaku_sampai' => '2026-12-31'], "'berlaku_sampai' lebih awal dari 'berlaku_sejak'"],
        [['batas_bawah' => '10', 'batas_atas' => '9'], "'batas_atas' lebih kecil dari 'batas_bawah'"],
        [['batas_bawah' => '-1', 'batas_atas' => '-1.01'], "'batas_atas' lebih kecil dari 'batas_bawah'"],
        // Sebagai float, kedua batas ini sama besar.
        [['batas_bawah' => '90071992547409920.2', 'batas_atas' => '90071992547409920.1'], "'batas_atas' lebih kecil dari 'batas_bawah'"],
    ]);

    it('menolak daftar verifikator yang salah bentuk', function (mixed $daftar, string $masalah) {
        expect(periksaBaris(barisContoh(['diverifikasi_oleh' => $daftar])))
            ->toBe(["contoh.tarif: kolom 'diverifikasi_oleh' {$masalah}"]);
    })->with([
        'daftar kosong' => [[], 'kosong'],
        'teks' => ['pemeriksa-1', 'harus daftar teks'],
        'objek' => [['id' => 'pemeriksa-1'], 'harus daftar teks'],
        'berisi angka' => [['pemeriksa-1', 2], 'harus daftar teks'],
        'berisi daftar' => [[['pemeriksa-1']], 'harus daftar teks'],
        'berisi null' => [[null], 'harus daftar teks'],
        'berisi teks kosong' => [['pemeriksa-1', ' '], 'berisi teks kosong'],
        'berisi NUL' => [["pemeriksa\0"], 'berisi karakter NUL'],
    ]);

    it('menolak kolom teks bertipe lain atau berisi NUL', function (string $kolom, mixed $isi, string $masalah) {
        $nama = $kolom === 'kode' ? '(baris tanpa kode)' : 'contoh.tarif';

        expect(periksaBaris(barisContoh([$kolom => $isi])))->toBe(["{$nama}: kolom '{$kolom}' {$masalah}"]);
    })->with([
        'kode', 'parameter', 'kategori', 'satuan', 'satuan_batas', 'dasar_hukum', 'sumber',
    ])->with([
        'angka' => [1, 'harus teks'],
        'bool' => [false, 'harus teks'],
        'daftar' => [[], 'harus teks'],
        'NUL' => ["\0", 'berisi karakter NUL'],
    ]);

    it('menolak teks kosong di kolom opsional', function (string $kolom, string $kosong) {
        expect(periksaBaris(barisContoh([$kolom => $kosong])))
            ->toBe(["contoh.tarif: kolom '{$kolom}' berisi teks kosong, kolom kosong harus ditulis null"]);
    })->with(['parameter', 'kategori', 'satuan_batas', 'sumber'])->with(['', ' ', "\n\u{A0}"]);

    it('menganggap teks yang hanya berisi karakter tak terlihat sebagai kosong', function (string $kosong) {
        foreach (['kode', 'nilai', 'satuan', 'berlaku_sejak', 'dasar_hukum', 'tanggal_verifikasi'] as $kolom) {
            $nama = $kolom === 'kode' ? '(baris tanpa kode)' : 'contoh.tarif';

            expect(periksaBaris(barisContoh([$kolom => $kosong])))->toBe(["{$nama}: kolom '{$kolom}' kosong"]);
        }

        foreach (['parameter', 'kategori', 'satuan_batas', 'sumber'] as $kolom) {
            expect(periksaBaris(barisContoh([$kolom => $kosong])))
                ->toBe(["contoh.tarif: kolom '{$kolom}' berisi teks kosong, kolom kosong harus ditulis null"]);
        }

        expect(periksaBaris(barisContoh(['diverifikasi_oleh' => ['pemeriksa-1', $kosong]])))
            ->toBe(["contoh.tarif: kolom 'diverifikasi_oleh' berisi teks kosong"]);
    })->with(['spasi lebar nol' => ["\u{200B}"], 'campuran' => [" \u{200B}\u{3164}\n"]]);

    it('tidak menganggap UTF-8 rusak sebagai kosong', function () {
        expect(periksaBaris(barisContoh(['kode' => "\xFF", 'nilai' => "\xFF"])))->toBe([
            "\\377: kolom 'kode' tidak boleh berisi spasi atau karakter tak terlihat",
            "\\377: kolom 'nilai' harus teks desimal, misalnya \"2.5\"",
        ]);
    });

    it('menolak spasi dan karakter tak terlihat di kode, dan menampilkannya di pesan', function (string $karakter, string $tampil) {
        $masalah = "kolom 'kode' tidak boleh berisi spasi atau karakter tak terlihat";

        expect(periksaBaris(barisContoh(['kode' => "{$karakter}contoh.a"])))->toBe(["{$tampil}contoh.a: {$masalah}"])
            ->and(periksaBaris(barisContoh(['kode' => "contoh{$karakter}.a"])))->toBe(["contoh{$tampil}.a: {$masalah}"])
            ->and(periksaBaris(barisContoh(['kode' => "contoh.a{$karakter}"])))->toBe(["contoh.a{$tampil}: {$masalah}"]);
    })->with([
        'spasi' => [' ', '\u{0020}'],
        'tab' => ["\t", '\t'],
        'baris baru' => ["\n", '\n'],
        'spasi tanpa putus' => ["\u{A0}", '\u{00A0}'],
        'spasi lebar nol' => ["\u{200B}", '\u{200B}'],
        'BOM' => ["\u{FEFF}", '\u{FEFF}'],
        'pembalik arah teks' => ["\u{202E}", '\u{202E}'],
        // Empat berikut di luar kategori Unicode untuk pemisah dan kendali.
        'pengisi Hangul' => ["\u{3164}", '\u{3164}'],
        'braille kosong' => ["\u{2800}", '\u{2800}'],
        'variation selector' => ["\u{FE0F}", '\u{FE0F}'],
        'lainnya' => ["\u{034F}\u{115F}\u{1160}\u{17B4}\u{17B5}\u{180B}\u{180D}\u{180F}\u{FE00}\u{FFA0}\u{1D159}\u{E0100}\u{E01EF}", '\u{034F}\u{115F}\u{1160}\u{17B4}\u{17B5}\u{180B}\u{180D}\u{180F}\u{FE00}\u{FFA0}\u{1D159}\u{E0100}\u{E01EF}'],
        'UTF-8 rusak' => ["\xFF", '\377'],
    ]);

    it('mendahulukan masalah NUL di kode', function () {
        expect(periksaBaris(barisContoh(['kode' => "a\0 b"])))->toBe(["a\\000\\u{0020}b: kolom 'kode' berisi karakter NUL"]);
    });

    it('menolak kode dengan karakter lain atau titik yang salah letak', function (string $kode) {
        expect(periksaBaris(barisContoh(['kode' => $kode])))->toBe([
            "{$kode}: kolom 'kode' hanya boleh berisi huruf A-Z dan a-z (bukan huruf beraksen atau "
            .'aksara lain yang mirip), angka, dan garis bawah, dengan satu titik di antara bagiannya',
        ]);
    })->with([
        'kode dengan huruf beraksen dan tanda baca' => "contoh.TARIF_2-b/\u{E9}e\u{301}",
        'huruf beraksen, satu karakter' => "contoh.tarif\u{E9}",
        'huruf beraksen, huruf dan tanda terpisah' => "contoh.tarife\u{301}",
        // Tampak seperti "contoh.a".
        'huruf Kiril yang mirip a' => "contoh.\u{430}",
        'huruf Yunani yang mirip o' => "c\u{3BF}ntoh.a",
        'huruf lebar penuh' => "contoh.\u{FF41}",
        'angka Arab' => "contoh.\u{661}",
        'titik lebar penuh' => "contoh\u{FF0E}a",
        'strip' => 'contoh.a-b',
        'garis miring' => 'contoh/a',
        'titik di awal' => '.contoh.a',
        'titik di akhir' => 'contoh.a.',
        'titik ganda' => 'contoh..a',
        'hanya titik' => '.',
    ]);

    it('melaporkan semua kesalahan sekaligus tanpa masalah turunan', function () {
        $baris = barisContoh([
            'kode' => ' ',
            'nilai' => 2.5,
            // Batas dan tanggal akhir tidak sah, jadi urutannya tidak ikut dibandingkan.
            'batas_bawah' => '10',
            'batas_atas' => '1e0',
            'berlaku_sampai' => '2026-02-30',
            'diverifikasi_oleh' => [],
            'catatan' => 'x',
        ]);

        expect(periksaBaris($baris))->toBe([
            "(baris tanpa kode): kolom 'kode' kosong",
            "(baris tanpa kode): kolom 'nilai' harus teks desimal, misalnya \"2.5\"",
            "(baris tanpa kode): kolom 'batas_atas' harus teks desimal, misalnya \"2.5\"",
            "(baris tanpa kode): kolom 'berlaku_sampai' harus tanggal kalender yang sah berbentuk YYYY-MM-DD",
            "(baris tanpa kode): kolom 'diverifikasi_oleh' kosong",
            "(baris tanpa kode): kolom 'catatan' tidak dikenal",
        ]);
    });
});
