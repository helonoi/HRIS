<?php

// Semua berkas contoh disusun di sini byte demi byte. Tidak ada dokumen sungguhan.

use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Files\FileChecker;

const JENIS_BERKAS_TOLAK_TAK_TERBACA = 'Berkas ditolak: tidak ada atau tidak bisa dibaca.';
const JENIS_BERKAS_TOLAK_KOSONG = 'Berkas ditolak: kosong.';
const JENIS_BERKAS_TOLAK_TERLALU_BESAR = 'Berkas ditolak: lebih besar dari 10 MiB.';
const JENIS_BERKAS_TOLAK_ISI = 'Berkas ditolak: isinya bukan PDF, JPEG, atau PNG.';
const JENIS_BERKAS_TOLAK_GAMBAR_RUSAK = 'Berkas ditolak: gambarnya rusak atau terpotong.';

function pdfUjiJenis(): string
{
    return "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
}

/** Abu-abu 1x1 piksel, kecuali ukurannya diganti. */
function pngUjiJenis(int $lebar = 1, int $tinggi = 1): string
{
    $bagian = fn (string $nama, string $isi): string => pack('N', strlen($isi)).$nama.$isi.pack('N', crc32($nama.$isi));

    return "\x89PNG\r\n\x1a\n"
        .$bagian('IHDR', pack('NNCCCCC', $lebar, $tinggi, 8, 0, 0, 0, 0))
        .$bagian('IDAT', (string) gzcompress("\0\0"))
        .$bagian('IEND', '');
}

/** Hanya kepala JPEG 300x500 dan penutupnya; $exif menambah segmen sebelum ukuran gambar. */
function jpegUjiJenis(string $exif = ''): string
{
    return "\xFF\xD8\xFF\xE0".pack('n', 16)."JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
        .($exif === '' ? '' : "\xFF\xE1".pack('n', strlen($exif) + 2).$exif)
        ."\xFF\xC0".pack('n', 11)."\x08".pack('nn', 500, 300)."\x01\x01\x11\0"
        ."\xFF\xD9";
}

/** Arsip tar yang nama berkas pertamanya `%PDF-1.7`, jadi lima byte pertamanya cocok dengan PDF. */
function tarUjiJenis(): string
{
    $kepala = str_pad(str_pad('%PDF-1.7', 100, "\0")."0000644\0"."0000000\0"."0000000\0"
        ."00000000000\0"."00000000000\0".'        '.'0'.str_repeat("\0", 100)."ustar\x0000", 512, "\0");
    $jumlah = array_sum(array_map(ord(...), str_split($kepala)));

    return substr_replace($kepala, sprintf("%06o\0 ", $jumlah), 148, 8).str_repeat("\0", 1024);
}

function zipUjiJenis(string $nama): string
{
    return "PK\x03\x04".pack('vvvvvVVVvv', 20, 0, 0, 0, 0, crc32('isi'), 3, 3, strlen($nama), 0).$nama.'isi';
}

/** @return string Alasan penolakan, atau `diterima`. */
function alasanTolakJenisBerkas(string $path): string
{
    try {
        new FileChecker()->check($path);
    } catch (FileRejected $galat) {
        expect($galat->getPrevious())->toBeNull();

        return $galat->getMessage();
    }

    return 'diterima';
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/hris-jenis-berkas-'.bin2hex(random_bytes(8));
    mkdir($this->folder);

    $this->tulis = function (string $isi, string $nama = 'berkas', ?int $ukuran = null): string {
        $path = "{$this->folder}/{$nama}";
        file_put_contents($path, $isi);

        if ($ukuran !== null) {
            $berkas = fopen($path, 'r+b');
            ftruncate($berkas, $ukuran);
            fclose($berkas);
        }

        return $path;
    };
});

afterEach(function () {
    array_map(unlink(...), glob("{$this->folder}/*"));
    rmdir($this->folder);
});

describe('berkas yang diterima', function () {
    it('mengenali jenis dari isinya, apa pun namanya', function (string $isi, FileType $jenis, string $nama) {
        expect(new FileChecker()->check(($this->tulis)($isi, $nama)))->toBe($jenis);
    })->with([
        'PDF' => [pdfUjiJenis(), FileType::Pdf],
        'PNG' => [pngUjiJenis(), FileType::Png],
        'JPEG' => [jpegUjiJenis(), FileType::Jpeg],
        // Ukuran gambar baru ada jauh setelah potongan awal yang dibaca lapis pertama.
        'JPEG dengan EXIF besar' => [jpegUjiJenis("Exif\0\0".str_repeat('x', 60_000)), FileType::Jpeg],
    ])->with(['a.pdf', 'a.jpg', 'a.png', 'a.exe', 'tanpa-ekstensi']);

    it('menerima berkas tepat 10 MiB tanpa memuat seluruh isinya', function () {
        $path = ($this->tulis)(pdfUjiJenis(), ukuran: 10_485_760);

        memory_reset_peak_usage();
        $sebelum = memory_get_usage();

        expect(new FileChecker()->check($path))->toBe(FileType::Pdf)
            ->and(memory_get_peak_usage() - $sebelum)->toBeLessThan(1_048_576);
    });
});

describe('ukuran yang ditolak', function () {
    it('menolak berkas kosong', function () {
        expect(alasanTolakJenisBerkas(($this->tulis)('', 'a.pdf')))->toBe(JENIS_BERKAS_TOLAK_KOSONG);
    });

    it('menolak berkas lebih satu byte dari 10 MiB', function (string $isi) {
        expect(alasanTolakJenisBerkas(($this->tulis)($isi, ukuran: 10_485_761)))->toBe(JENIS_BERKAS_TOLAK_TERLALU_BESAR);
    })->with([
        'PDF yang sah' => [pdfUjiJenis()],
        // Alasannya tetap ukuran, karena ukuran diperiksa sebelum isi.
        'jenis yang ditolak' => ['MZ'],
    ]);

    it('memakai ukuran terbaru, bukan yang tersimpan di cache stat', function () {
        $path = ($this->tulis)(pdfUjiJenis());
        // Class-nya dimuat lebih dulu, karena autoload juga mengganti isi cache stat.
        alasanTolakJenisBerkas($path);
        $berkas = fopen($path, 'r+b');

        // Cache stat hanya mengingat satu jalur terakhir, jadi tidak ada expect() di antaranya.
        filesize($path);
        ftruncate($berkas, 10_485_761);
        $ukuranBasi = filesize($path);
        $alasan = alasanTolakJenisBerkas($path);
        fclose($berkas);

        expect($alasan)->toBe(JENIS_BERKAS_TOLAK_TERLALU_BESAR)
            ->and($ukuranBasi)->toBe(strlen(pdfUjiJenis()));
    });
});

describe('isi yang ditolak', function () {
    it('menolak jenis lain yang diberi nama PDF atau JPEG', function (string $isi, string $nama) {
        expect(alasanTolakJenisBerkas(($this->tulis)($isi, $nama)))->toBe(JENIS_BERKAS_TOLAK_ISI);
    })->with([
        'HTML' => ['<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'],
        'SVG' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'],
        'ZIP' => [zipUjiJenis('a.txt')],
        'XLSX' => [zipUjiJenis('[Content_Types].xml').zipUjiJenis('xl/workbook.xml')],
        'HEIC' => [pack('N', 24).'ftypheic'.pack('N', 0).'mif1heic'.str_repeat("\0", 64)],
        'program Windows' => ['MZ'.str_repeat("\0", 126)."PE\0\0"],
        'program Linux' => ["\x7FELF\x02\x01\x01".str_repeat("\0", 57)],
        'skrip shell' => ["#!/bin/sh\necho halo\n"],
        'GIF' => ["GIF89a\x01\0\x01\0\0\0\0;"],
    ])->with(['a.pdf', 'a.jpg']);

    it('menolak PDF yang tidak diawali tepat %PDF-', function (string $awalan) {
        expect(alasanTolakJenisBerkas(($this->tulis)($awalan.pdfUjiJenis())))->toBe(JENIS_BERKAS_TOLAK_ISI);
    })->with(['baris baru' => ["\n"], 'BOM' => ["\xEF\xBB\xBF"], 'HTML' => ["<script>alert(1)</script>\n"]]);

    it('menolak isi yang hanya awalannya mirip jenis yang diterima', function (string $isi) {
        expect(alasanTolakJenisBerkas(($this->tulis)($isi)))->toBe(JENIS_BERKAS_TOLAK_ISI);
    })->with([
        'tar berawalan %PDF-' => [tarUjiJenis()],
        // getimagesize() sendiri menerima yang ini.
        'PNG tanpa IHDR' => ["\x89PNG\r\n\x1a\n".pack('N', 13).'XXXX'.pack('NN', 1, 1).str_repeat("\0", 9)],
    ]);

    it('menolak gambar yang terpotong di mana pun sebelum ukurannya terbaca', function (string $gambar, int $batas) {
        $terpotong = array_map(fn (int $panjang) => substr($gambar, 0, $panjang), range(1, $batas));
        $alasan = array_map(fn (string $isi) => alasanTolakJenisBerkas(($this->tulis)($isi)), $terpotong);

        // Potongan yang sangat pendek belum dikenali sebagai gambar sama sekali.
        expect($alasan)->each->toBeIn([JENIS_BERKAS_TOLAK_ISI, JENIS_BERKAS_TOLAK_GAMBAR_RUSAK])
            ->and(end($alasan))->toBe(JENIS_BERKAS_TOLAK_GAMBAR_RUSAK);
    })->with([
        'PNG, sampai sebelum kedalaman bit' => [pngUjiJenis(), 24],
        'JPEG, sampai sebelum lebar' => [jpegUjiJenis(), 28],
    ]);

    it('menolak gambar tanpa lebar atau tanpa tinggi', function (int $lebar, int $tinggi) {
        expect(alasanTolakJenisBerkas(($this->tulis)(pngUjiJenis($lebar, $tinggi))))->toBe(JENIS_BERKAS_TOLAK_GAMBAR_RUSAK);
    })->with([[0, 1], [1, 0]]);
});

describe('berkas yang tidak bisa dibaca', function () {
    it('menolak berkas hilang dan folder', function () {
        expect(alasanTolakJenisBerkas("{$this->folder}/hilang.pdf"))->toBe(JENIS_BERKAS_TOLAK_TAK_TERBACA)
            ->and(alasanTolakJenisBerkas($this->folder))->toBe(JENIS_BERKAS_TOLAK_TAK_TERBACA);
    });
});

it('tidak menyertakan jalur berkas di jejak exception', function () {
    // php.ini produksi sudah membuang argumen; dinyalakan supaya tes ini benar-benar menguji kode.
    $semula = ini_set('zend.exception_ignore_args', '0');

    try {
        new FileChecker()->check("{$this->folder}/surat-dokter-fiktif.pdf");
    } catch (FileRejected $galat) {
        $argumen = $galat->getTrace()[0]['args'];
    } finally {
        ini_set('zend.exception_ignore_args', (string) $semula);
    }

    expect($argumen)->toHaveCount(1)
        ->and($argumen[0])->toBeInstanceOf(SensitiveParameterValue::class);
});
