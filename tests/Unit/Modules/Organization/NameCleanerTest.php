<?php

use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Services\NameCleaner;

it('menghitung panjang nama per karakter setelah dirapikan', function () {
    $mentah = "\u{00A0}".str_repeat('é', 74)." \t ".str_repeat('é', 75)."\n";
    $rapi = str_repeat('é', 74).' '.str_repeat('é', 75);

    expect([mb_strlen($mentah), mb_strlen($rapi)])->toBe([154, 150])
        ->and(NameCleaner::clean($mentah))->toBe($rapi)
        ->and(fn () => NameCleaner::clean("{$rapi}é"))->toThrow(NameRejected::class, 'Nama paling panjang 150 karakter.');
});

it('merapikan spasi berderet sebanyak apa pun', function () {
    // Str::squish() mengembalikan null untuk deretan sepanjang ini.
    $spasi = str_repeat(' ', 100_000);

    expect(NameCleaner::clean("{$spasi}Uji{$spasi}Satu{$spasi}"))->toBe('Uji Satu');
});

it('menolak nama yang tidak bisa disimpan utuh', function (string $nama) {
    expect(fn () => NameCleaner::clean($nama))->toThrow(NameRejected::class, 'Nama memuat karakter yang tidak bisa dibaca.');
})->with(['UTF-8 rusak' => "Uji\xFFSatu", 'UTF-8 terpotong' => "Uji \xC3", 'NUL di tengah' => "Uji\0Satu"]);

it('tidak mengubah karakter tanpa lebar di tengah nama', function () {
    expect(NameCleaner::clean("Uji\u{200B}Satu"))->toBe("Uji\u{200B}Satu");
});
