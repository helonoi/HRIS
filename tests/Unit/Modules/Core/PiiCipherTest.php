<?php

// Semua kunci dibuat acak saat tes berjalan. Kode wilayah 99 tidak ada, jadi NIK-nya fiktif.

use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Encryption\PiiDecryptionFailed;
use App\Modules\Core\Encryption\PiiKeyRejected;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

const NIK_KUNCI_PII = '9971024508900003';

function acakKunciPii(int $panjang = 32): string
{
    return 'base64:'.base64_encode(random_bytes($panjang));
}

/** Teks lain untuk byte yang sama: bit sisa di karakter terakhir base64 tidak dipakai. */
function samaranKunciPii(string $kunci): string
{
    return substr($kunci, 0, -2).chr(ord(substr($kunci, -2, 1)) + 1).'=';
}

function pasangKunciPii(mixed $kunci, mixed $index, mixed $lama = null, ?string $app = null, array $appLama = []): void
{
    Container::getInstance()->instance('config', new Repository([
        'pii' => ['key' => $kunci, 'previous_keys' => $lama, 'index_key' => $index],
        'app' => ['key' => $app, 'previous_keys' => $appLama],
    ]));
}

/** Menangkap exception beserta argumen jejaknya, tanpa frame milik Pest. */
function galatKunciPii(Closure $aksi): ?Throwable
{
    try {
        $aksi();

        return null;
    } catch (Throwable $galat) {
        $jejak = $galat->getTrace();
        $batas = array_search(__FUNCTION__, array_column($jejak, 'function'), true);
        new ReflectionProperty(Exception::class, 'trace')->setValue($galat, array_slice($jejak, 0, $batas));

        return $galat;
    }
}

/** @return list<string> Rahasia yang terlihat lewat dump() atau print_r(), sebagai teks maupun byte mentah. */
function bocorKunciPii(mixed $isi, string ...$rahasia): array
{
    $tampak = new CliDumper()->dump(new VarCloner()->cloneVar($isi), true).print_r($isi, true);
    $teks = str_replace('base64:', '', $rahasia);
    $bentuk = [...$teks, ...array_map(base64_decode(...), $teks)];

    // Potongan pendek dilewati, karena bisa muncul secara kebetulan.
    return array_values(array_filter($bentuk, fn (string $satu) => strlen($satu) > 8 && str_contains($tampak, $satu)));
}

beforeEach(function () {
    [$this->kunci, $this->index] = [acakKunciPii(), acakKunciPii()];
    pasangKunciPii($this->kunci, $this->index);
    $this->cipher = new PiiCipher;
    // php.ini produksi sudah membuang argumen; dinyalakan supaya tes ini benar-benar menguji kode.
    $this->semula = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->semula);
    Container::setInstance(null);
});

it('menghasilkan ciphertext berbeda untuk nilai yang sama, dan membukanya kembali', function (string $nilai) {
    [$satu, $dua] = [$this->cipher->encrypt($nilai), $this->cipher->encrypt($nilai)];

    expect($satu)->not->toBe($dua)
        ->and(array_map($this->cipher->decrypt(...), [$satu, $dua]))->toBe([$nilai, $nilai]);
})->with([NIK_KUNCI_PII, '', 'é "/\\', "\0\xFF"]);

it('membaca dengan kunci lama, tetapi selalu menulis dengan PII_KEY', function () {
    $nilaiLama = $this->cipher->encrypt(NIK_KUNCI_PII);
    [$baru, $lain] = [acakKunciPii(), acakKunciPii()];

    pasangKunciPii($baru, $this->index, "{$lain} , {$this->kunci}"); // Spasi di sekitar koma diabaikan.
    $nilaiBaru = $this->cipher->encrypt(NIK_KUNCI_PII);
    expect($this->cipher->decrypt($nilaiLama))->toBe(NIK_KUNCI_PII);

    pasangKunciPii($baru, $this->index, $lain);
    $galat = galatKunciPii(fn () => $this->cipher->decrypt($nilaiLama));

    expect($this->cipher->decrypt($nilaiBaru))->toBe(NIK_KUNCI_PII)
        ->and($galat)->toBeInstanceOf(PiiDecryptionFailed::class)
        ->and($galat->getMessage())->toContain('kuncinya tidak ada di PII_KEY maupun PII_PREVIOUS_KEYS')
        ->and($galat->getPrevious())->toBeNull()
        ->and(bocorKunciPii($galat, $nilaiLama, $baru, $lain, $this->index))->toBe([]);
});

it('menolak ciphertext yang satu karakternya diubah, di posisi mana pun', function () {
    $asli = $this->cipher->encrypt(NIK_KUNCI_PII);
    $pengganti = [...range('A', 'Z'), ...range('a', 'z'), ...str_split('0123456789+/=-_ ')];

    foreach (str_split($asli) as $posisi => $semula) {
        foreach (array_diff($pengganti, [$semula]) as $karakter) {
            $galat = galatKunciPii(fn () => $this->cipher->decrypt(substr_replace($asli, $karakter, $posisi, 1)));
            $lolos["{$posisi}: {$semula} menjadi {$karakter}"] = ! $galat instanceof PiiDecryptionFailed;
        }
    }

    expect(array_filter($lolos))->toBe([]);
});

it('menolak isi yang bukan hasil enkripsi tanpa memperlihatkannya', function (string $isi) {
    $galat = galatKunciPii(fn () => $this->cipher->decrypt($isi));
    expect($galat)->toBeInstanceOf(PiiDecryptionFailed::class)->and(bocorKunciPii($galat, $isi))->toBe([]);
})->with([
    'kosong' => '',
    'belum terenkripsi' => NIK_KUNCI_PII,
    'tanpa tag' => base64_encode('{"iv":"","value":"","mac":""}'),
    'isian bukan teks' => base64_encode('{"iv":[],"value":1,"mac":null,"tag":""}'),
]);

it('membuat blind index hex per jenis, yang tetap sama setelah PII_KEY diganti', function () {
    // Rumus ini tersimpan di database: mengubahnya membuat semua index lama tidak ditemukan.
    $kunciJenis = hash_hmac('sha256', 'nik', base64_decode(substr($this->index, 7)), true);
    pasangKunciPii(acakKunciPii(), $this->index);
    $index = $this->cipher->blindIndex('nik', NIK_KUNCI_PII);

    expect($index)->toBe(hash_hmac('sha256', NIK_KUNCI_PII, $kunciJenis))->toMatch('/^[0-9a-f]{64}$/')
        ->and($this->cipher->blindIndex('npwp', NIK_KUNCI_PII))->not->toBe($index)
        ->and($this->cipher->blindIndex('a', 'bc'))->not->toBe($this->cipher->blindIndex('ab', 'c'));
});

it('menolak kunci yang salah di setiap operasi, dengan nama variabelnya saja', function (array $kunci, string $alasan) {
    pasangKunciPii(...$kunci);
    $rahasia = explode(',', implode(',', [...array_slice($kunci, 0, 4), ...$kunci[4] ?? []]));
    foreach (['encrypt' => [], 'decrypt' => [], 'blindIndex' => ['nik']] as $operasi => $jenis) {
        $galat = galatKunciPii(fn () => $this->cipher->{$operasi}(...[...$jenis, NIK_KUNCI_PII]));

        expect($galat)->toBeInstanceOf(PiiKeyRejected::class)
            ->and($galat->getMessage())->toBe("Kunci data pribadi ditolak: {$alasan}.")
            ->and(bocorKunciPii($galat, NIK_KUNCI_PII, ...$rahasia))->toBe([]);
    }
})->with(function () {
    [$a, $b, $c, $d] = [acakKunciPii(), acakKunciPii(), acakKunciPii(), acakKunciPii()];
    $alasan = 'salah bentuk, seharusnya base64: diikuti 32 byte acak';

    yield 'PII_KEY kosong' => [['', $b], 'PII_KEY kosong'];
    yield 'PII_INDEX_KEY kosong' => [[$a, null], 'PII_INDEX_KEY kosong'];
    yield 'kunci lama kosong di tengah' => [[$a, $b, "{$c},,{$d}"], 'PII_PREVIOUS_KEYS urutan ke-2 kosong'];

    foreach ([
        'tanpa awalan' => substr($a, 7),
        '31 byte' => acakKunciPii(31),
        '33 byte' => acakKunciPii(33),
        'bukan base64' => substr_replace($a, '!', 20, 1),
        'berisi spasi' => substr_replace($a, ' ', 20, 0),
        'base64 tidak baku' => samaranKunciPii($a),
        'bukan teks' => true,
    ] as $nama => $salah) {
        yield "PII_KEY {$nama}" => [[$salah, $b], "PII_KEY {$alasan}"];
        yield "PII_INDEX_KEY {$nama}" => [[$b, $salah], "PII_INDEX_KEY {$alasan}"];
        yield "kunci lama {$nama}" => [[$b, $c, $salah], "PII_PREVIOUS_KEYS urutan ke-1 {$alasan}"];
    }

    yield 'index = PII_KEY' => [[$a, $a], 'PII_INDEX_KEY sama dengan PII_KEY'];
    yield 'kunci lama = PII_KEY' => [[$a, $b, "{$c},{$a}"], 'PII_PREVIOUS_KEYS urutan ke-2 sama dengan PII_KEY'];
    yield 'kunci lama = index' => [[$a, $b, $b], 'PII_PREVIOUS_KEYS urutan ke-1 sama dengan PII_INDEX_KEY'];
    yield 'kunci lama ganda' => [[$a, $b, "{$c},{$c}"], 'PII_PREVIOUS_KEYS urutan ke-2 sama dengan PII_PREVIOUS_KEYS urutan ke-1'];
    yield 'index = APP_KEY' => [[$a, $b, null, $b], 'PII_INDEX_KEY sama dengan APP_KEY'];
    yield 'APP_KEY ditulis dengan teks lain' => [[$a, $b, null, samaranKunciPii($a)], 'PII_KEY sama dengan APP_KEY'];
    yield 'APP_KEY tanpa base64' => [[$a, $b, null, base64_decode(substr($a, 7))], 'PII_KEY sama dengan APP_KEY'];
    yield 'kunci lama = APP_KEY lama' => [[$a, $b, $c, null, [$d, $c]], 'PII_PREVIOUS_KEYS urutan ke-1 sama dengan APP_PREVIOUS_KEYS urutan ke-2'];
});

it('tidak memperlihatkan nilai dan kunci lewat dump() setelah dipakai', function () {
    $this->cipher->blindIndex('nik', $this->cipher->decrypt($this->cipher->encrypt(NIK_KUNCI_PII)));

    expect(bocorKunciPii($this->cipher, NIK_KUNCI_PII, $this->kunci, $this->index))->toBe([]);

    // Pemeriksanya sendiri memang mengenali kunci, sebagai teks maupun byte, di argumen jejak.
    $lempar = fn (string ...$rahasia) => throw new LogicException;
    $galat = galatKunciPii(fn () => $lempar($this->kunci, base64_decode(substr($this->kunci, 7))));
    expect(bocorKunciPii($galat, $this->kunci))->toHaveCount(2);
});
