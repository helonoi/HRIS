<?php

use App\Filament\InitialsAvatarProvider;
use App\Models\User;

function gambarAvatar(?string $nama): string
{
    $alamat = new InitialsAvatarProvider()->get(new User()->forceFill(['name' => $nama]));

    expect($alamat)->toStartWith('data:image/svg+xml;base64,');

    return base64_decode(substr($alamat, strlen('data:image/svg+xml;base64,')), true);
}

/** Dibaca seperti browser membacanya: SVG yang rusak menghasilkan galat. */
function inisialAvatar(?string $nama): string
{
    $svg = new DOMDocument;
    expect($svg->loadXML(gambarAvatar($nama)))->toBeTrue();

    $elemen = array_map(fn (DOMElement $satu) => $satu->nodeName, iterator_to_array($svg->getElementsByTagName('*'), false));
    expect($elemen)->toBe(['svg', 'rect', 'text']);

    return $svg->textContent;
}

test('inisial diambil dari dua kata pertama', function (?string $nama, string $inisial) {
    expect(inisialAvatar($nama))->toBe($inisial);
})->with([
    'dua kata' => ['Siti Fiktif', 'SF'],
    'tiga kata' => ['Budi Contoh Rekaan', 'BC'],
    'satu kata' => ['Suharto', 'S'],
    'satu huruf' => ['a', 'A'],
    'huruf kecil' => ['ayu lestari', 'AL'],
    'spasi berlebih' => ["  Siti \t\u{00A0}  Fiktif ", 'SF'],
    'tanda baca di depan kata' => ['(Alm.) "Budi"', 'AB'],
    'angka nol' => ['0', '0'],
    'aksen terpisah' => ["e\u{0301}lodie O'Neil", "E\u{0301}O"],
    'huruf non-Latin' => ['山田 太郎', '山太'],
    'emoji di depan kata' => ['😀 Budi 🎉Contoh', 'BC'],
    'hanya emoji' => ['👩🏽‍💻 🎉', '👩🏽‍💻'],
    'kosong' => ['', '?'],
    'null' => [null, '?'],
    'hanya spasi' => ["  \t ", '?'],
]);

test('karakter HTML dan karakter kontrol tidak merusak gambar', function (string $nama, string $inisial) {
    expect(inisialAvatar($nama))->toBe($inisial);
})->with([
    ['<script>alert(1)</script>', 'S'],
    ['"><img src=x onerror=alert(1)> Budi', 'IS'],
    ['</text></svg> &amp;', 'TA'],
    ['<>', '<'],
    ['&&', '&'],
    ['"', '"'],
    ["\x01", "\u{FFFD}"],
]);

test('gambar tidak memuat alamat luar', function () {
    $svg = gambarAvatar('https://contoh.test/a.png //contoh.test');

    // Pengenal format SVG, bukan alamat yang dibuka browser. Tanpa itu gambarnya tidak tampil.
    expect(substr_count($svg, 'xmlns="http://www.w3.org/2000/svg"'))->toBe(1)
        ->and(str_replace('xmlns="http://www.w3.org/2000/svg"', '', $svg))->not->toMatch('#//|:|href|src|url\(|<image|<use|<style#i');
});
