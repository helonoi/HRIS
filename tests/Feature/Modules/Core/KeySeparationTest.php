<?php

use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Encryption\PiiKeyRejected;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeys;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->server = $_SERVER;
    $this->env = array_map(
        fn () => 'base64:'.base64_encode(random_bytes(32)),
        array_flip(['APP_KEY', 'APP_PREVIOUS_KEYS', 'PII_KEY', 'PII_PREVIOUS_KEYS', 'PII_INDEX_KEY', 'FILES_KEY', 'FILES_PREVIOUS_KEYS']),
    );
    // Membaca ulang config seperti saat aplikasi menyala dengan nilai .env ini.
    $this->pasang = function (array $ganti): void {
        $this->env = [...$this->env, ...$ganti];
        $_SERVER = [...$this->server, ...$this->env];
        $app = require config_path('app.php');
        config([
            'app.key' => $app['key'],
            'app.previous_keys' => $app['previous_keys'],
            'pii' => require config_path('pii.php'),
            'filesystems' => require config_path('filesystems.php'),
        ]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
    };
    $this->nik = '9971024508900006';
});

afterEach(fn () => $_SERVER = $this->server);

it('tetap menyala saat kunci berkas dan data pribadi sama, dan baru menolak saat dipakai', function () {
    ($this->pasang)(['PII_KEY' => $this->env['FILES_KEY']]);

    // Proses baru, karena aplikasi di tes ini sudah menyala sebelum kuncinya diganti.
    expect(Process::path(base_path())->env($this->env)->run([PHP_BINARY, 'artisan', 'about'])->successful())->toBeTrue();
    $this->get('/up')->assertOk();
    expect(Crypt::decryptString(Crypt::encryptString('isi')))->toBe('isi')
        ->and(fn () => app(FileKeys::class)->wrap('kunci'))->toThrow(new FileCipherFailed('FILES_KEY sama dengan PII_KEY'))
        ->and(fn () => app(PiiCipher::class)->encrypt($this->nik))->toThrow(new PiiKeyRejected('PII_KEY sama dengan FILES_KEY'));
});

it('hanya menggagalkan berkas bila kunci berkas sama dengan kunci aplikasi', function (string $variabel, string $sebutan) {
    ($this->pasang)(['FILES_KEY' => $this->env[$variabel]]);
    $pii = app(PiiCipher::class);

    $this->get('/up')->assertOk();
    expect(Crypt::decryptString(Crypt::encryptString('isi')))->toBe('isi')
        ->and($pii->decrypt($pii->encrypt($this->nik)))->toBe($this->nik)
        ->and(fn () => app(FileKeys::class)->wrap('kunci'))->toThrow(new FileCipherFailed("FILES_KEY sama dengan {$sebutan}"));
})->with([['APP_KEY', 'APP_KEY'], ['APP_PREVIOUS_KEYS', 'APP_PREVIOUS_KEYS urutan ke-1']]);

// env() mengubah teks "true" menjadi boolean.
it('tidak menahan satu kelompok karena kelompok lain belum diisi dengan benar', function (string $nilai) {
    $berkas = random_bytes(32);
    ($this->pasang)(array_fill_keys(['PII_KEY', 'PII_PREVIOUS_KEYS', 'PII_INDEX_KEY'], $nilai));
    expect(app(FileKeys::class)->unwrap(app(FileKeys::class)->wrap($berkas)) === $berkas)->toBeTrue();

    $kunci = array_map(fn () => 'base64:'.base64_encode(random_bytes(32)), ['PII_KEY' => 0, 'PII_PREVIOUS_KEYS' => 0, 'PII_INDEX_KEY' => 0]);
    ($this->pasang)([...$kunci, 'FILES_KEY' => $nilai, 'FILES_PREVIOUS_KEYS' => $nilai]);
    $pii = app(PiiCipher::class);
    expect($pii->decrypt($pii->encrypt($this->nik)))->toBe($this->nik);
})->with(['', 'true', 'rusak']);
