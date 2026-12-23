<?php

// Semua kunci dan isi berkas dibuat acak saat tes berjalan.

use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeys;
use Illuminate\Config\Repository;
use Illuminate\Encryption\Encrypter;

const SANDI_UUID = '0f8e2c1a-9b7d-4e6f-8a3b-5c4d3e2f1a0b';
const SANDI_KEPALA = 24;
const SANDI_POTONGAN = 65_536 + 17;
const SANDI_GAGAL_RUSAK = 'Enkripsi berkas gagal: berkas rusak, terpotong, atau tidak cocok dengan kunci dan uuid-nya.';
const SANDI_GAGAL_BACA = 'Enkripsi berkas gagal: berkas tidak bisa dibaca.';
const SANDI_GAGAL_TULIS = 'Enkripsi berkas gagal: berkas tidak bisa ditulis.';
const SANDI_GAGAL_HABIS = 'Enkripsi berkas gagal: berkas sumber tidak terbaca sampai habis.';
const SANDI_GAGAL_BUNGKUS = 'Enkripsi berkas gagal: kunci berkas rusak, atau dibungkus dengan kunci yang tidak ada di FILES_KEY dan FILES_PREVIOUS_KEYS.';

/** Aliran yang membaca dan menulis sedikit-sedikit, dan bisa dibuat gagal di tengah. */
final class AliranUjiSandi
{
    /** @var resource|null Diisi PHP. */
    public $context;

    public static string $isi = '';

    /** Byte yang diserahkan sebelum $akhir terjadi. */
    public static int $batas = PHP_INT_MAX;

    /** @var 'galat'|'macet'|'habis' */
    public static string $akhir = 'habis';

    private int $posisi = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $bagian = substr(self::$isi, $this->posisi, max(0, min($count, 1_000, self::$batas - $this->posisi)));
        $this->posisi += strlen($bagian);

        return $bagian === '' && self::$akhir === 'galat' ? false : $bagian;
    }

    public function stream_write(string $data): int
    {
        $bagian = substr($data, 0, min(1_000, self::$batas - strlen(self::$isi)));
        self::$isi .= $bagian;

        return strlen($bagian);
    }

    public function stream_eof(): bool
    {
        return self::$akhir === 'habis' && $this->posisi >= min(self::$batas, strlen(self::$isi));
    }

    /** @return array{size: int} */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$isi)];
    }
}

function kunciUjiSandi(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

function penyandiUji(?string $kunci = null, ?string $kunciLama = null): FileCipher
{
    return new FileCipher(pembungkusUjiSandi($kunci ?? kunciUjiSandi(), $kunciLama));
}

function pembungkusUjiSandi(mixed $kunci, mixed $kunciLama = null): FileKeys
{
    return new FileKeys(new Repository(['filesystems' => ['encryption' => ['key' => $kunci, 'previous_keys' => $kunciLama]]]));
}

/** @return resource */
function aliranSandi(string $isi = '')
{
    $aliran = fopen('php://temp', 'w+b');
    fwrite($aliran, $isi);
    rewind($aliran);

    return $aliran;
}

/** @return array{string, string} Berkas terenkripsi dan kunci terbungkusnya. */
function sandikanUji(FileCipher $penyandi, string $isi, string $uuid = SANDI_UUID): array
{
    $kunci = $penyandi->encrypt(aliranSandi($isi), $hasil = aliranSandi(), $uuid);

    return [stream_get_contents($hasil, offset: 0), $kunci];
}

function bukaSandiUji(FileCipher $penyandi, string $sandi, string $kunci, string $uuid = SANDI_UUID): string
{
    return implode('', iterator_to_array($penyandi->open(aliranSandi($sandi), $kunci, $uuid)));
}

/** Hasil open() sengaja tidak diiterasi: kegagalan harus muncul sebelum itu. */
function alasanGagalSandi(Closure $aksi): string
{
    try {
        $aksi();
    } catch (FileCipherFailed $galat) {
        expect($galat->getPrevious())->toBeNull();

        return $galat->getMessage();
    }

    return 'berhasil';
}

/** @return list<string> Kepala, lalu tiap potongan. */
function potonganSandi(string $sandi): array
{
    return [substr($sandi, 0, SANDI_KEPALA), ...str_split(substr($sandi, SANDI_KEPALA), SANDI_POTONGAN)];
}

function ubahSatuBitSandi(string $sandi, int $posisi): string
{
    $sandi[$posisi] = $sandi[$posisi] ^ "\x01";

    return $sandi;
}

beforeEach(function () {
    AliranUjiSandi::$isi = '';
    AliranUjiSandi::$batas = PHP_INT_MAX;
    AliranUjiSandi::$akhir = 'habis';
    stream_wrapper_register('uji-sandi', AliranUjiSandi::class);
});

afterEach(fn () => stream_wrapper_unregister('uji-sandi'));

describe('isi berkas', function () {
    it('kembali utuh, dengan satu potongan akhir', function (int $ukuran, int $potongan) {
        $isi = $ukuran === 0 ? '' : random_bytes($ukuran);
        [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), $isi);

        // Dibandingkan lewat hash, supaya kegagalan tidak mencetak seluruh isinya.
        expect(hash('sha256', bukaSandiUji($penyandi, $sandi, $kunci)))->toBe(hash('sha256', $isi))
            ->and(strlen($sandi))->toBe(SANDI_KEPALA + $ukuran + 17 * $potongan);
    })->with([
        'kosong' => [0, 1],
        'satu byte' => [1, 1],
        'kurang satu byte dari satu potongan' => [65_535, 1],
        'tepat satu potongan' => [65_536, 1],
        'lebih satu byte dari satu potongan' => [65_537, 2],
        'tepat dua potongan' => [131_072, 2],
        '10 MiB' => [10_485_760, 160],
    ]);

    it('tidak terbaca di hasil enkripsi', function () {
        $isi = str_repeat('SURAT DOKTER FIKTIF ', 10_000);
        [$sandi, $kunci] = sandikanUji(penyandiUji(), $isi);

        expect(str_contains($sandi, 'DOKTER'))->toBeFalse()
            ->and(str_contains($kunci.base64_decode($kunci), 'DOKTER'))->toBeFalse();
    });

    it('memakai kunci yang berbeda untuk setiap berkas', function () {
        $keys = pembungkusUjiSandi(kunciUjiSandi());
        [$sandiA, $kunciA] = sandikanUji(new FileCipher($keys), 'isi yang sama');
        [$sandiB, $kunciB] = sandikanUji(new FileCipher($keys), 'isi yang sama');

        expect($keys->unwrap($kunciA) === $keys->unwrap($kunciB))->toBeFalse()
            ->and($sandiA === $sandiB)->toBeFalse();
    });

    it('diproses tanpa dimuat seluruhnya ke memori', function () {
        $sumber = tmpfile();
        for ($i = 0; $i < 160; $i++) {
            fwrite($sumber, random_bytes(65_536));
        }
        rewind($sumber);
        $sandi = tmpfile();
        $penyandi = penyandiUji();
        $hash = hash_init('sha256');
        $ukuran = 0;

        memory_reset_peak_usage();
        $sebelum = memory_get_usage();
        $kunci = $penyandi->encrypt($sumber, $sandi, SANDI_UUID);
        rewind($sandi);
        foreach ($penyandi->open($sandi, $kunci, SANDI_UUID) as $potongan) {
            hash_update($hash, $potongan);
            $ukuran += strlen($potongan);
        }
        $puncak = memory_get_peak_usage() - $sebelum;

        rewind($sumber);
        hash_update_stream($asli = hash_init('sha256'), $sumber);
        expect($puncak)->toBeLessThan(1_048_576)
            ->and($ukuran)->toBe(10_485_760)
            ->and(hash_final($hash))->toBe(hash_final($asli));
    });
});

describe('berkas yang diubah', function () {
    it('ditolak sebelum isinya diserahkan', function (Closure $ubah, int $ukuran) {
        $penyandi = penyandiUji();
        [$sandi, $kunci] = sandikanUji($penyandi, random_bytes($ukuran));
        [$lain] = sandikanUji($penyandi, random_bytes($ukuran));
        $diubah = implode('', $ubah(potonganSandi($sandi), potonganSandi($lain)));

        expect($diubah === $sandi)->toBeFalse()
            ->and(alasanGagalSandi(fn () => $penyandi->open(aliranSandi($diubah), $kunci, SANDI_UUID)))->toBe(SANDI_GAGAL_RUSAK);
    })->with([
        'kepala diubah' => [fn (array $p) => array_replace($p, [ubahSatuBitSandi($p[0], 0)])],
        'potongan pertama diubah' => [fn (array $p) => array_replace($p, [1 => ubahSatuBitSandi($p[1], 1_000)])],
        'potongan tengah diubah' => [fn (array $p) => array_replace($p, [2 => ubahSatuBitSandi($p[2], 1_000)])],
        'byte terakhir diubah' => [fn (array $p) => array_replace($p, [3 => ubahSatuBitSandi($p[3], -1)])],
        'potongan ditukar' => [fn (array $p) => [$p[0], $p[2], $p[1], $p[3]]],
        'potongan digandakan' => [fn (array $p) => [$p[0], $p[1], $p[1], $p[2], $p[3]]],
        'potongan pertama dihapus' => [fn (array $p) => [$p[0], $p[2], $p[3]]],
        'potongan tengah dihapus' => [fn (array $p) => [$p[0], $p[1], $p[3]]],
        'potongan akhir dihapus' => [fn (array $p) => array_slice($p, 0, 3)],
        'terpotong satu byte' => [fn (array $p) => [...array_slice($p, 0, 3), substr($p[3], 0, -1)]],
        'tinggal kepala' => [fn (array $p) => [$p[0]]],
        'kepala terpotong' => [fn (array $p) => [substr($p[0], 0, -1)]],
        'dikosongkan' => [fn () => ['']],
        'ditambah satu byte di akhir' => [fn (array $p) => [...$p, 'x']],
        'ditambah potongan di akhir' => [fn (array $p) => [...$p, $p[1]]],
        'disambung berkas lain' => [fn (array $p, array $lain) => [...$p, ...$lain]],
        'potongan dari berkas lain' => [fn (array $p, array $lain) => [$p[0], $p[1], $lain[2], $p[3]]],
        'seluruhnya berkas lain' => [fn (array $p, array $lain) => $lain],
    ])->with(['potongan akhir penuh' => 3 * 65_536, 'potongan akhir pendek' => 2 * 65_536 + 100]);

    it('ditolak bila uuid-nya bukan milik berkas itu', function (int $ukuran) {
        [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), str_repeat('x', $ukuran));
        $uuidLain = '1f8e2c1a-9b7d-4e6f-8a3b-5c4d3e2f1a0b';

        expect(alasanGagalSandi(fn () => $penyandi->open(aliranSandi($sandi), $kunci, $uuidLain)))->toBe(SANDI_GAGAL_RUSAK);
    })->with([0, 100, 65_537]);

    it('mengikat uuid di setiap potongan, bukan hanya yang pertama', function () {
        $keys = pembungkusUjiSandi(kunciUjiSandi());
        [$sandi, $kunci] = sandikanUji(new FileCipher($keys), str_repeat('x', 65_537));
        [$kepala, $pertama, $akhir] = potonganSandi($sandi);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($kepala, $keys->unwrap($kunci));

        expect(sodium_crypto_secretstream_xchacha20poly1305_pull($state, $pertama, SANDI_UUID))->toBeArray()
            ->and(sodium_crypto_secretstream_xchacha20poly1305_pull($state, $akhir))->toBeFalse()
            ->and(sodium_crypto_secretstream_xchacha20poly1305_pull($state, $akhir, SANDI_UUID))->toBeArray();
    });

    it('tidak memengaruhi isi yang sudah lolos pemeriksaan', function () {
        $isi = random_bytes(200_000);
        [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), $isi);
        $sumber = tmpfile();
        fwrite($sumber, $sandi);
        rewind($sumber);

        $hasil = $penyandi->open($sumber, $kunci, SANDI_UUID);
        ftruncate($sumber, 100);

        expect(implode('', iterator_to_array($hasil)) === $isi)->toBeTrue();
    });
});

it('hanya menaruh isi terenkripsi di berkas sementara, lalu menghapusnya', function () {
    [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), str_repeat('SURAT DOKTER FIKTIF ', 200_000));
    $sumber = aliranSandi($sandi);
    $daftar = fn (): array => glob(sys_get_temp_dir().'/php*');
    $sebelum = $daftar();

    $hasil = $penyandi->open($sumber, $kunci, SANDI_UUID);
    expect(str_contains($hasil->current(), 'DOKTER'))->toBeTrue();
    $sementara = array_values(array_diff($daftar(), $sebelum));

    expect($sementara)->toHaveCount(1)
        ->and(file_get_contents($sementara[0]) === $sandi)->toBeTrue();

    unset($hasil);
    expect(file_exists($sementara[0]))->toBeFalse();
});

describe('aliran yang bermasalah', function () {
    it('membaca dan menulis sedikit-sedikit tanpa kehilangan isi', function () {
        $isi = random_bytes(150_000);
        $penyandi = penyandiUji();
        AliranUjiSandi::$isi = $isi;
        $kunci = $penyandi->encrypt(fopen('uji-sandi://a', 'rb'), $hasil = aliranSandi(), SANDI_UUID);
        $sandi = stream_get_contents($hasil, offset: 0);
        AliranUjiSandi::$isi = $sandi;

        expect(implode('', iterator_to_array($penyandi->open(fopen('uji-sandi://a', 'rb'), $kunci, SANDI_UUID))) === $isi)->toBeTrue();

        AliranUjiSandi::$isi = '';
        $kunci = $penyandi->encrypt(aliranSandi($isi), fopen('uji-sandi://a', 'wb'), SANDI_UUID);
        expect(bukaSandiUji($penyandi, AliranUjiSandi::$isi, $kunci) === $isi)->toBeTrue();
    });

    it('menolak sumber yang berhenti di tengah, alih-alih menyimpan sebagian', function (string $akhir, string $alasan) {
        AliranUjiSandi::$isi = random_bytes(150_000);
        AliranUjiSandi::$batas = 100_000;
        AliranUjiSandi::$akhir = $akhir;

        expect(alasanGagalSandi(fn () => penyandiUji()->encrypt(fopen('uji-sandi://a', 'rb'), aliranSandi(), SANDI_UUID)))->toBe($alasan);
    })->with([
        'galat baca' => ['galat', SANDI_GAGAL_BACA],
        'macet' => ['macet', SANDI_GAGAL_BACA],
        // Seperti berkas yang dipotong pihak lain, atau galat disk yang terlihat sebagai akhir berkas.
        'habis sebelum waktunya' => ['habis', SANDI_GAGAL_HABIS],
    ]);

    it('menolak sumber yang posisinya tidak di awal', function () {
        $sumber = aliranSandi('isi lengkap');
        fread($sumber, 4);

        expect(alasanGagalSandi(fn () => penyandiUji()->encrypt($sumber, aliranSandi(), SANDI_UUID)))->toBe(SANDI_GAGAL_HABIS);
    });

    it('gagal bila hasilnya hanya tertulis sebagian', function (int $batas) {
        AliranUjiSandi::$batas = $batas;

        expect(alasanGagalSandi(fn () => penyandiUji()->encrypt(aliranSandi(random_bytes(150_000)), fopen('uji-sandi://a', 'wb'), SANDI_UUID)))
            ->toBe(SANDI_GAGAL_TULIS);
    })->with([
        'tidak sama sekali' => 0,
        'sebagian kepala' => 10,
        // Hasil lengkapnya 150.075 byte, jadi hanya penulisan terakhir yang kurang.
        'kurang lima byte' => 150_070,
    ]);
});

describe('uuid', function () {
    it('menerima huruf besar maupun kecil untuk berkas yang sama', function () {
        [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), 'isi', strtoupper(SANDI_UUID));

        expect(bukaSandiUji($penyandi, $sandi, $kunci, SANDI_UUID))->toBe('isi')
            ->and(bukaSandiUji($penyandi, $sandi, $kunci, strtoupper(SANDI_UUID)))->toBe('isi');
    });

    it('ditolak dengan alasannya sendiri bila salah bentuk', function (string $uuid) {
        [$sandi, $kunci] = sandikanUji($penyandi = penyandiUji(), 'isi');
        $alasan = 'Enkripsi berkas gagal: uuid berkas salah bentuk.';

        expect(alasanGagalSandi(fn () => $penyandi->encrypt(aliranSandi('isi'), aliranSandi(), $uuid)))->toBe($alasan)
            ->and(alasanGagalSandi(fn () => $penyandi->open(aliranSandi($sandi), $kunci, $uuid)))->toBe($alasan);
    })->with(['', '12', SANDI_UUID.' ', '{'.SANDI_UUID.'}']);
});

describe('kunci', function () {
    it('lama tetap membuka berkas lama, dan berkas baru memakai kunci yang sekarang', function () {
        [$lama, $lebihLama, $baru] = [kunciUjiSandi(), kunciUjiSandi(), kunciUjiSandi()];
        [$sandi, $kunci] = sandikanUji(penyandiUji($lama), 'isi lama');
        $sesudah = penyandiUji($baru, "{$lebihLama},{$lama}");
        [$sandiBaru, $kunciBaru] = sandikanUji($sesudah, 'isi baru');

        expect(bukaSandiUji($sesudah, $sandi, $kunci))->toBe('isi lama')
            ->and(bukaSandiUji(penyandiUji($baru), $sandiBaru, $kunciBaru))->toBe('isi baru')
            ->and(alasanGagalSandi(fn () => penyandiUji($baru, $lebihLama)->open(aliranSandi($sandi), $kunci, SANDI_UUID)))->toBe(SANDI_GAGAL_BUNGKUS);
    });

    it('berkas yang terbungkus rusak ditolak', function (string $kunci) {
        expect(alasanGagalSandi(fn () => penyandiUji()->open(aliranSandi('x'), $kunci, SANDI_UUID)))->toBe(SANDI_GAGAL_BUNGKUS);
    })->with(['', 'bukan base64', base64_encode('{}'), base64_encode('{"iv":"","value":"","mac":""}')]);

    it('kosong atau salah bentuk ditolak sebelum ada yang ditulis', function (Closure $rusak, bool $lama) {
        $benar = kunciUjiSandi();
        [$sandi, $kunci] = sandikanUji(penyandiUji($benar), 'isi');
        $nilai = $rusak($benar);
        $penyandi = new FileCipher($lama ? pembungkusUjiSandi($benar, "{$benar},{$nilai}") : pembungkusUjiSandi($nilai));
        $alasan = 'Enkripsi berkas gagal: '.($lama ? 'FILES_PREVIOUS_KEYS' : 'FILES_KEY')
            .' kosong atau salah bentuk, seharusnya `base64:` diikuti 32 byte dalam base64.';

        $hasil = aliranSandi();

        expect(alasanGagalSandi(fn () => $penyandi->encrypt(aliranSandi('isi'), $hasil, SANDI_UUID)))->toBe($alasan)
            ->and(fstat($hasil)['size'])->toBe(0)
            ->and(alasanGagalSandi(fn () => $penyandi->open(aliranSandi($sandi), $kunci, SANDI_UUID)))->toBe($alasan);
    })->with([
        'kosong' => [fn () => ''],
        'null' => [fn () => null],
        'tanpa awalan' => [fn (string $k) => substr($k, 7)],
        '32 karakter biasa' => [fn () => bin2hex(random_bytes(16))],
        '31 byte' => [fn () => 'base64:'.base64_encode(random_bytes(31))],
        '33 byte' => [fn () => 'base64:'.base64_encode(random_bytes(33))],
        'bukan base64' => [fn (string $k) => substr_replace($k, '!', 10, 0)],
        'spasi di depan' => [fn (string $k) => " {$k}"],
        'tanpa padding' => [fn (string $k) => rtrim($k, '=')],
    ])->with(['FILES_KEY' => false, 'FILES_PREVIOUS_KEYS' => true]);

    it('berkas dibungkus tanpa serialisasi PHP', function () {
        $keys = pembungkusUjiSandi($kunci = kunciUjiSandi());
        $encrypter = new Encrypter(base64_decode(substr($kunci, 7)), 'aes-256-cbc');
        [, $terbungkus] = sandikanUji(new FileCipher($keys), 'isi');

        expect(strlen($encrypter->decryptString($terbungkus)))->toBe(32)
            ->and(alasanGagalSandi(fn () => $keys->unwrap($encrypter->encrypt(random_bytes(32)))))
            ->toBe('Enkripsi berkas gagal: kunci berkas salah panjang.');
    });
});

it('tidak menyertakan kunci atau isi berkas di pesan dan jejak exception', function (Closure $aksi) {
    $isi = random_bytes(100_000);
    [$kunci, $kunciLama] = [kunciUjiSandi(), kunciUjiSandi()];
    $keys = pembungkusUjiSandi($kunci);
    [$sandi, $terbungkus] = sandikanUji(new FileCipher($keys), $isi);
    $rahasia = ['isi' => substr($isi, 0, 32), 'terbungkus' => $terbungkus, 'uuid' => SANDI_UUID, 'berkas' => $keys->unwrap($terbungkus)];
    foreach (['FILES_KEY' => $kunci, 'FILES_PREVIOUS_KEYS' => $kunciLama] as $nama => $nilai) {
        $rahasia += [$nama => substr($nilai, 7), "{$nama} mentah" => base64_decode(substr($nilai, 7))];
    }

    // php.ini produksi sudah membuang argumen; dinyalakan supaya tes ini benar-benar menguji kode.
    $semula = ini_set('zend.exception_ignore_args', '0');
    try {
        $aksi($kunci, $kunciLama, $isi, $sandi, $terbungkus);
        $galat = null;
    } catch (FileCipherFailed $galat) {
    } finally {
        ini_set('zend.exception_ignore_args', (string) $semula);
    }

    // Hanya bagian jejak milik kode kita; sisanya milik tes ini dan Pest.
    $jejak = array_filter($galat?->getTrace() ?? [], fn (array $baris) => str_starts_with($baris['class'] ?? '', 'App\\')
        || str_contains($baris['file'] ?? '', '/app/Modules/'));
    $teks = $galat?->getMessage().print_r(array_column($jejak, 'args'), true);

    expect($galat?->getPrevious())->toBeNull()
        ->and($jejak)->not->toBeEmpty()
        ->and(array_keys(array_filter($rahasia, fn (string $nilai) => str_contains($teks, $nilai))))->toBe([]);
})->with([
    'kunci sekarang salah bentuk' => [fn (string $k, string $lama, string $isi) => penyandiUji("{$k}x")->encrypt(aliranSandi($isi), aliranSandi(), SANDI_UUID)],
    'kunci lama salah bentuk' => [fn (string $k, string $lama, string $isi, string $sandi, string $t) => penyandiUji($k, "{$lama},x{$lama}")->open(aliranSandi($sandi), $t, SANDI_UUID)],
    'kunci lama tidak ada' => [fn (string $k, string $lama, string $isi, string $sandi, string $t) => penyandiUji($lama)->open(aliranSandi($sandi), $t, SANDI_UUID)],
    'berkas rusak' => [fn (string $k, string $lama, string $isi, string $sandi, string $t) => penyandiUji($k, $lama)->open(aliranSandi("{$sandi}x"), $t, SANDI_UUID)],
    'gagal membungkus' => [fn (string $k, string $lama, string $isi) => pembungkusUjiSandi("{$k}x")->wrap(substr($isi, 0, 32))],
    'gagal ditulis' => [fn (string $k, string $lama, string $isi) => penyandiUji($k, $lama)->encrypt(aliranSandi($isi), fopen('php://memory', 'rb'), SANDI_UUID)],
    'uuid salah bentuk' => [fn (string $k, string $lama, string $isi) => penyandiUji($k, $lama)->encrypt(aliranSandi($isi), aliranSandi(), SANDI_UUID.'x')],
]);
