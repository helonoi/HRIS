<?php

use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Encryption\PiiDecryptionFailed;
use App\Modules\Core\Encryption\PiiKeyRejected;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Process;

beforeEach(fn () => $this->server = $_SERVER);
afterEach(fn () => $_SERVER = $this->server);

it('membaca ketiga kunci dari variabel lingkungannya masing-masing', function () {
    $kunci = array_map(fn () => random_bytes(32), ['PII_KEY' => 0, 'PII_PREVIOUS_KEYS' => 0, 'PII_INDEX_KEY' => 0]);
    $_SERVER = [...$_SERVER, ...array_map(fn (string $byte) => 'base64:'.base64_encode($byte), $kunci)];
    config(['pii' => require config_path('pii.php')]);
    [$cipher, $nik] = [app(PiiCipher::class), '9971024508900004'];

    // Memakai Encrypter tersendiri, supaya yang terbukti kunci dan AES-256-nya.
    expect(new Encrypter($kunci['PII_KEY'], 'aes-256-cbc')->decryptString($cipher->encrypt($nik)))->toBe($nik)
        ->and($cipher->decrypt(new Encrypter($kunci['PII_PREVIOUS_KEYS'], 'aes-256-cbc')->encryptString($nik)))->toBe($nik)
        ->and($cipher->blindIndex('nik', $nik))
        ->toBe(hash_hmac('sha256', $nik, hash_hmac('sha256', 'nik', $kunci['PII_INDEX_KEY'], true)))
        // Kunci index tidak ikut dicoba saat membaca.
        ->and(fn () => $cipher->decrypt(new Encrypter($kunci['PII_INDEX_KEY'], 'aes-256-cbc')->encryptString($nik)))
        ->toThrow(PiiDecryptionFailed::class, 'kuncinya tidak ada');
});

it('tetap menyala saat ketiga kunci kosong, dan baru menolak saat dipakai', function () {
    $kosong = ['PII_KEY' => '', 'PII_PREVIOUS_KEYS' => '', 'PII_INDEX_KEY' => ''];
    $_SERVER = [...$_SERVER, ...$kosong];
    config(['pii' => require config_path('pii.php')]);

    // Proses baru, karena aplikasi di tes ini sudah menyala sebelum kuncinya dikosongkan.
    expect(Process::path(base_path())->env($kosong)->run([PHP_BINARY, 'artisan', 'about'])->successful())->toBeTrue();
    $this->get('/up')->assertOk();
    expect(fn () => app(PiiCipher::class)->encrypt('9971024508900004'))->toThrow(PiiKeyRejected::class, 'PII_KEY kosong');
});
