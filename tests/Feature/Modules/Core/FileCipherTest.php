<?php

use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;

/** Membaca ulang config/filesystems.php seperti saat aplikasi menyala dengan nilai .env ini. */
function pasangKunciBerkasUji(string $kunci, string $kunciLama = ''): void
{
    $semula = $_SERVER;
    $_SERVER['FILES_KEY'] = $kunci;
    $_SERVER['FILES_PREVIOUS_KEYS'] = $kunciLama;

    try {
        config()->set('filesystems', require config_path('filesystems.php'));
    } finally {
        $_SERVER = $semula;
    }
}

function kunciBerkasUjiAcak(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

const UUID_UJI_KUNCI_BERKAS = '7a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

it('membaca FILES_KEY dan FILES_PREVIOUS_KEYS, juga setelah kunci diganti', function () {
    [$lama, $baru] = [kunciBerkasUjiAcak(), kunciBerkasUjiAcak()];
    $sandi = tmpfile();

    pasangKunciBerkasUji($lama);
    $sumber = tmpfile();
    fwrite($sumber, 'isi fiktif');
    rewind($sumber);
    $kunci = app(FileCipher::class)->encrypt($sumber, $sandi, UUID_UJI_KUNCI_BERKAS);

    pasangKunciBerkasUji($baru, $lama);
    rewind($sandi);
    expect(implode('', iterator_to_array(app(FileCipher::class)->open($sandi, $kunci, UUID_UJI_KUNCI_BERKAS))))->toBe('isi fiktif');

    pasangKunciBerkasUji($baru);
    expect(fn () => app(FileCipher::class)->open($sandi, $kunci, UUID_UJI_KUNCI_BERKAS))->toThrow(FileCipherFailed::class, 'FILES_PREVIOUS_KEYS');
});

it('tetap menyala saat kunci berkas kosong atau salah bentuk', function (string $kunci, string $kunciLama, string $variabel) {
    pasangKunciBerkasUji($kunci, $kunciLama);

    $this->get('/')->assertRedirect('/admin');
    $this->get('/up')->assertOk();
    $penyandi = app(FileCipher::class);

    expect(fn () => $penyandi->encrypt(tmpfile(), tmpfile(), UUID_UJI_KUNCI_BERKAS))
        ->toThrow(FileCipherFailed::class, "{$variabel} kosong atau salah bentuk");
})->with([
    'kosong' => ['', '', 'FILES_KEY'],
    // env() mengubah teks ini menjadi boolean.
    'true' => ['true', '', 'FILES_KEY'],
    'salah bentuk' => ['rusak', '', 'FILES_KEY'],
    'kunci lama salah bentuk' => [fn () => kunciBerkasUjiAcak(), 'rusak', 'FILES_PREVIOUS_KEYS'],
]);

// Perlu aplikasi yang menyala: Laravel mengubah warning PHP, yang bisa memuat jalur, menjadi ErrorException.
it('gagal dengan alasannya sendiri, bukan warning PHP', function () {
    pasangKunciBerkasUji(kunciBerkasUjiAcak());
    $penyandi = app(FileCipher::class);
    $hanyaBaca = fopen('/dev/null', 'rb');
    $hanyaTulis = fopen('/dev/null', 'wb');

    expect(fn () => $penyandi->encrypt(tmpfile(), $hanyaBaca, UUID_UJI_KUNCI_BERKAS))->toThrow(new FileCipherFailed('berkas tidak bisa ditulis'))
        ->and(fn () => $penyandi->encrypt($hanyaTulis, tmpfile(), UUID_UJI_KUNCI_BERKAS))->toThrow(new FileCipherFailed('berkas tidak bisa dibaca'));
});
