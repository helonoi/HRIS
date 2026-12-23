<?php

// Semua kunci dibuat acak saat tes berjalan. Kode wilayah 99 tidak ada, jadi NIK-nya fiktif.

use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Encryption\PiiKeyRejected;
use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeys;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

const NIK_PISAH_KUNCI = '9971024508900005';
const UUID_PISAH_KUNCI = '2c1a0f8e-9b7d-4e6f-8a3b-5c4d3e2f1a0b';
const CONFIG_PISAH_KUNCI = [
    'APP_KEY' => 'app.key',
    'APP_PREVIOUS_KEYS' => 'app.previous_keys',
    'PII_KEY' => 'pii.key',
    'PII_PREVIOUS_KEYS' => 'pii.previous_keys',
    'PII_INDEX_KEY' => 'pii.index_key',
    'FILES_KEY' => 'filesystems.encryption.key',
    'FILES_PREVIOUS_KEYS' => 'filesystems.encryption.previous_keys',
];

function acakPisahKunci(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/** Mengisi setiap variabel dengan kunci yang berbeda, kecuali yang ada di $ganti. */
function pasangPisahKunci(array $ganti = []): void
{
    $config = new Repository;
    foreach (CONFIG_PISAH_KUNCI as $variabel => $letak) {
        $nilai = array_key_exists($variabel, $ganti) ? $ganti[$variabel] : acakPisahKunci();
        // config/app.php sudah memecah daftarnya, sedangkan dua daftar lain masih berupa teks.
        $config->set($letak, $variabel === 'APP_PREVIOUS_KEYS' && is_string($nilai) ? explode(',', $nilai) : $nilai);
    }
    Container::getInstance()->instance('config', $config);
}

/** @return resource */
function aliranPisahKunci(string $isi = '')
{
    fwrite($aliran = fopen('php://memory', 'w+b'), $isi);
    rewind($aliran);

    return $aliran;
}

/** @return array<string, Closure> Semua operasi yang memakai kunci kelompok itu. */
function operasiPisahKunci(string $kelompok): array
{
    $berkas = new FileCipher(new FileKeys(config()));
    $pii = new PiiCipher;

    return $kelompok === 'FILES' ? [
        'simpan' => function () use ($berkas) {
            try {
                $berkas->encrypt(aliranPisahKunci('isi'), $hasil = aliranPisahKunci(), UUID_PISAH_KUNCI);
            } finally {
                expect(fstat($hasil)['size'])->toBe(0);
            }
        },
        'buka' => fn () => $berkas->open(aliranPisahKunci('x'), 'x', UUID_PISAH_KUNCI),
    ] : [
        'simpan' => fn () => $pii->encrypt(NIK_PISAH_KUNCI),
        'buka' => fn () => $pii->decrypt('x'),
        'cari' => fn () => $pii->blindIndex('nik', NIK_PISAH_KUNCI),
    ];
}

/** Memastikan setiap operasi ditolak dengan alasan ini, tanpa isi kunci di pesan maupun jejaknya. */
function periksaTolakPisahKunci(string $kelompok, string $alasan, string $kunci): void
{
    foreach (operasiPisahKunci($kelompok) as $operasi) {
        try {
            $galat = null;
            $operasi();
        } catch (FileCipherFailed|PiiKeyRejected $galat) {
        }

        $jejak = array_filter($galat?->getTrace() ?? [], fn (array $baris) => str_starts_with($baris['class'] ?? '', 'App\\'));
        $teks = $galat?->getMessage().print_r(array_column($jejak, 'args'), true);

        expect($galat?->getMessage())->toBe(($kelompok === 'FILES' ? 'Enkripsi berkas gagal' : 'Kunci data pribadi ditolak').": {$alasan}.")
            ->and($galat->getPrevious())->toBeNull()
            ->and($jejak)->not->toBeEmpty()
            // Tanpa karakter terakhir, yang berbeda di penulisan base64 lain.
            ->and(str_contains($teks, substr($kunci, 7, -2)))->toBeFalse()
            ->and(str_contains($teks, base64_decode(substr($kunci, 7))))->toBeFalse();
    }
}

// php.ini produksi sudah membuang argumen; dinyalakan supaya jejaknya benar-benar teruji.
beforeEach(fn () => $this->semula = ini_set('zend.exception_ignore_args', '0'));

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->semula);
    Container::setInstance(null);
});

it('menolak kunci yang sama dengan kunci kelompok lain, juga bila base64-nya ditulis lain', function (string $variabel, string $lain, bool $samaran) {
    $kunci = acakPisahKunci();
    // Bit sisa di karakter terakhir base64 tidak dipakai, jadi teks ini berisi byte yang sama.
    $teksLain = $samaran ? substr($kunci, 0, -2).chr(ord($kunci[-2]) + 1).'=' : $kunci;
    $isi = fn (string $nama, string $teks) => str_contains($nama, 'PREVIOUS') ? acakPisahKunci().",{$teks}" : $teks;
    $sebutan = fn (string $nama) => str_contains($nama, 'PREVIOUS') ? "{$nama} urutan ke-2" : $nama;
    pasangPisahKunci([$variabel => $isi($variabel, $kunci), $lain => $isi($lain, $teksLain)]);

    periksaTolakPisahKunci(strtok($variabel, '_'), "{$sebutan($variabel)} sama dengan {$sebutan($lain)}", $kunci);
})->with(function () {
    foreach (['FILES_KEY', 'FILES_PREVIOUS_KEYS'] as $berkas) {
        foreach (['APP_KEY', 'APP_PREVIOUS_KEYS', 'PII_KEY', 'PII_PREVIOUS_KEYS', 'PII_INDEX_KEY'] as $lain) {
            yield "{$berkas} = {$lain}" => [$berkas, $lain];

            if (str_starts_with($lain, 'PII')) {
                yield "{$lain} = {$berkas}" => [$lain, $berkas];
            }
        }
    }
})->with(['teks sama' => false, 'teks lain' => true]);

it('mengenali kunci kelompok lain dalam penulisan yang tidak rapi', function (string $variabel, string $lain, Closure $tulis, string $sebutan) {
    // 32 karakter biasa yang diapit spasi, supaya bentuk mentahnya terbukti tidak ikut dipangkas.
    $mentah = ' '.bin2hex(random_bytes(15)).' ';
    $kunci = 'base64:'.base64_encode($mentah);
    pasangPisahKunci([$variabel => $kunci, $lain => $tulis($kunci, $mentah)]);

    periksaTolakPisahKunci(strtok($variabel, '_'), "{$variabel} sama dengan {$sebutan}", $kunci);
})->with([
    'APP_KEY mentah' => ['FILES_KEY', 'APP_KEY', fn (string $k, string $mentah) => $mentah, 'APP_KEY'],
    'APP_PREVIOUS_KEYS mentah, dengan spasi' => ['FILES_KEY', 'APP_PREVIOUS_KEYS', fn (string $k, string $mentah) => "rusak,{$mentah}", 'APP_PREVIOUS_KEYS urutan ke-2'],
    'APP_PREVIOUS_KEYS dengan spasi' => ['FILES_KEY', 'APP_PREVIOUS_KEYS', fn (string $k) => "rusak , {$k} ", 'APP_PREVIOUS_KEYS urutan ke-2'],
    'PII_PREVIOUS_KEYS berisi potongan rusak dan kosong' => ['FILES_KEY', 'PII_PREVIOUS_KEYS', fn (string $k) => "rusak,, {$k} ,", 'PII_PREVIOUS_KEYS urutan ke-3'],
    'FILES_PREVIOUS_KEYS berisi potongan rusak dan kosong' => ['PII_KEY', 'FILES_PREVIOUS_KEYS', fn (string $k) => "rusak,, {$k} ,", 'FILES_PREVIOUS_KEYS urutan ke-3'],
]);

it('tetap bekerja walau kunci kelompok lain kosong atau salah bentuk', function (mixed $nilai) {
    $kosongkan = fn (string $kecuali) => array_fill_keys(array_filter(
        array_keys(CONFIG_PISAH_KUNCI), fn (string $nama) => ! str_starts_with($nama, $kecuali)), $nilai);

    pasangPisahKunci($kosongkan('FILES'));
    $berkas = new FileCipher(new FileKeys(config()));
    $kunci = $berkas->encrypt(aliranPisahKunci('isi'), $sandi = aliranPisahKunci(), UUID_PISAH_KUNCI);
    rewind($sandi);
    expect(implode('', iterator_to_array($berkas->open($sandi, $kunci, UUID_PISAH_KUNCI))))->toBe('isi');

    pasangPisahKunci($kosongkan('PII'));
    $pii = new PiiCipher;
    expect($pii->decrypt($pii->encrypt(NIK_PISAH_KUNCI)))->toBe(NIK_PISAH_KUNCI)
        ->and($pii->blindIndex('nik', NIK_PISAH_KUNCI))->toHaveLength(64);
})->with(['kosong' => '', 'null' => null, 'boolean' => true, 'rusak' => 'rusak', 'awalan saja' => 'base64:', 'koma saja' => ',,']);

it('melaporkan kunci sendiri yang salah bentuk lebih dulu', function () {
    $kunci = acakPisahKunci();
    pasangPisahKunci(['FILES_KEY' => $kunci, 'PII_KEY' => $kunci, 'FILES_PREVIOUS_KEYS' => 'rusak', 'PII_PREVIOUS_KEYS' => 'rusak']);

    periksaTolakPisahKunci('FILES', 'FILES_PREVIOUS_KEYS kosong atau salah bentuk, seharusnya `base64:` diikuti 32 byte dalam base64', $kunci);
    periksaTolakPisahKunci('PII', 'PII_PREVIOUS_KEYS urutan ke-1 salah bentuk, seharusnya base64: diikuti 32 byte acak', $kunci);
});
