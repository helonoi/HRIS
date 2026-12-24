<?php

// Semua berkas contoh disusun di sini byte demi byte. Tidak ada dokumen sungguhan.

use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeys;
use App\Modules\Core\Files\FileSealer;
use App\Modules\Core\Files\FileStoreFailed;
use Illuminate\Config\Repository;

const UUID_UJI_SEGEL = '3c9d1e7a-5b2f-4c8d-9a6e-1f0b2d4c6e8a';

/** Berkas biasa yang isinya berganti setiap kali dibuka, dan bisa habis sebelum waktunya. */
final class AliranUjiSegel
{
    /** @var resource|null Diisi PHP. */
    public $context;

    /** @var list<string> Isi untuk pembukaan pertama, kedua, dan seterusnya. */
    public static array $isi = [];

    public static int $dibuka = 0;

    public static int $terbaca = 0;

    public static int $batas = PHP_INT_MAX;

    private string $sekarang = '';

    private int $posisi = 0;

    /** @return array{mode: int} */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0100644];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->sekarang = self::$isi[self::$dibuka++] ?? '';

        return true;
    }

    public function stream_read(int $count): string
    {
        $bagian = substr($this->sekarang, $this->posisi, min($count, self::$batas - $this->posisi));
        $this->posisi += strlen($bagian);
        self::$terbaca += strlen($bagian);

        return $bagian;
    }

    public function stream_eof(): bool
    {
        return $this->posisi >= min(self::$batas, strlen($this->sekarang));
    }

    /** @return array{size: int} */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->sekarang)];
    }
}

/** @param  list<string>  $isi */
function aliranUjiSegel(array $isi, int $batas = PHP_INT_MAX): string
{
    [AliranUjiSegel::$isi, AliranUjiSegel::$batas, AliranUjiSegel::$dibuka, AliranUjiSegel::$terbaca] = [$isi, $batas, 0, 0];

    return 'uji-segel://surat-dokter-fiktif.pdf';
}

/** @return array{string, array{type: FileType, size: int, wrapped_key: string}} Isi terenkripsi dan keterangannya. */
function segelUji(string $path): array
{
    [$sandi, $keterangan] = app(FileSealer::class)->seal($path, UUID_UJI_SEGEL);

    return [(string) stream_get_contents($sandi), $keterangan];
}

/** @param  array{string, array{type: FileType, size: int, wrapped_key: string}}  $segel */
function bukaUjiSegel(array $segel): string
{
    $sandi = tmpfile();
    fwrite($sandi, $segel[0]);
    rewind($sandi);

    return implode('', iterator_to_array(app(FileCipher::class)->open($sandi, $segel[1]['wrapped_key'], UUID_UJI_SEGEL)));
}

/** @return list<string> Isi folder sementara PHP yang memuat isi asli berkas uji. Cukup awalnya yang dibaca. */
function salinanPolosUjiSegel(): array
{
    return array_values(array_filter(glob(sys_get_temp_dir().'/*'), fn (string $path): bool => is_file($path)
        && str_contains((string) @file_get_contents($path, length: 100_000), test()->penanda)));
}

function gagalUjiSegel(string $path): Throwable
{
    try {
        segelUji($path);
    } catch (Throwable $galat) {
        return $galat;
    }

    throw new LogicException('Seharusnya gagal.');
}

/** Menjalankan $aksi saat salinannya sudah diperiksa tetapi belum dienkripsi, yaitu saat FILES_KEY dibaca. */
function sebelumEnkripsiUjiSegel(Closure $aksi): void
{
    app()->instance(FileKeys::class, new FileKeys(new class(config()->all(), $aksi) extends Repository
    {
        /** @param  array<string, mixed>  $isi */
        public function __construct(array $isi, private readonly Closure $aksi)
        {
            parent::__construct($isi);
        }

        public function get($key, $default = null): mixed
        {
            ($this->aksi)();

            return parent::get($key, $default);
        }
    }));
}

beforeEach(function () {
    $this->penanda = bin2hex(random_bytes(16));
    // Lebih panjang dari dua potongan enkripsi.
    $this->isi = "%PDF-1.7\n".str_repeat("{$this->penanda}\n", 5_000)."%%EOF\n";
    $this->folder = sys_get_temp_dir().'/hris-segel-uji-'.bin2hex(random_bytes(8));
    $this->sumber = "{$this->folder}/surat-dokter-fiktif.pdf";

    mkdir($this->folder);
    file_put_contents($this->sumber, $this->isi);
    stream_wrapper_register('uji-segel', AliranUjiSegel::class);
    config(['filesystems.encryption.key' => 'base64:'.base64_encode(random_bytes(32))]);
    // php.ini produksi sudah membuang argumen dari jejak; dinyalakan supaya tes ini benar-benar menguji kode.
    $this->abaikanArgumen = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->abaikanArgumen);
    stream_wrapper_unregister('uji-segel');
    unlink($this->sumber);
    rmdir($this->folder);
});

it('mengenkripsi berkas menjadi isi yang bisa dibuka lagi', function (string $awal, FileType $jenis) {
    file_put_contents($this->sumber, $isi = $awal.$this->isi);
    $segel = segelUji($this->sumber);

    expect($segel[0])->not->toContain($this->penanda)
        ->and(bukaUjiSegel($segel) === $isi)->toBeTrue()
        ->and($segel[1])->toMatchArray(['type' => $jenis, 'size' => strlen($isi)])
        ->and(salinanPolosUjiSegel())->toBe([]);
})->with([
    'PDF' => ['', FileType::Pdf],
    'PNG' => ["\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNC5', 1, 1, 8, 0, 0, 0, 0).pack('N', 0), FileType::Png],
]);

it('membuka sumbernya sekali saja, jadi yang diperiksa sama dengan yang dienkripsi', function () {
    $segel = segelUji(aliranUjiSegel([$this->isi, "%PDF-1.7\npengganti", '<script>']));

    expect(AliranUjiSegel::$dibuka)->toBe(1)
        ->and(bukaUjiSegel($segel) === $this->isi)->toBeTrue();
});

it('memakai yang diperiksa walau sumbernya diganti, dari salinan yang hanya bisa dibaca aplikasi', function () {
    $izin = [];
    sebelumEnkripsiUjiSegel(function () use (&$izin) {
        $izin = array_map(fn (string $path): int => fileperms($path) & 0777, salinanPolosUjiSegel());
        file_put_contents($this->sumber, '<script>');
    });
    $segel = segelUji($this->sumber);

    expect($izin)->toBe([0600])
        ->and(bukaUjiSegel($segel) === $this->isi)->toBeTrue()
        ->and(salinanPolosUjiSegel())->toBe([]);
});

it('gagal tanpa meninggalkan salinan polos, dengan alasan yang tidak memuat jalur', function (Closure $sumber, Throwable $harapan) {
    // Exception-nya masih dipegang saat salinannya dicari, karena jejaknya bisa menahan salinan itu tetap ada.
    $galat = gagalUjiSegel($sumber->call($this));
    $argumen = array_column($galat->getTrace(), 'args', 'function');

    expect($galat)->toBeInstanceOf($harapan::class)
        ->and($galat->getMessage())->toBe($harapan->getMessage())
        ->and($galat->getPrevious())->toBeNull()
        ->and(salinanPolosUjiSegel())->toBe([])
        ->and($argumen['seal'][0])->toBeInstanceOf(SensitiveParameterValue::class)
        ->and($argumen['copy'][0] ?? $argumen['seal'][0])->toBeInstanceOf(SensitiveParameterValue::class);
})->with([
    'hilang' => [fn () => "{$this->folder}/hilang.pdf", new FileRejected('tidak ada atau tidak bisa dibaca')],
    'folder' => [fn () => $this->folder, new FileRejected('tidak ada atau tidak bisa dibaca')],
    'kosong' => [fn () => aliranUjiSegel(['']), new FileRejected('kosong')],
    'jenis lain' => [fn () => aliranUjiSegel(["<script>{$this->penanda}</script>"]), new FileRejected('isinya bukan PDF, JPEG, atau PNG')],
    'putus di tengah' => [fn () => aliranUjiSegel([$this->isi], 70_000), new FileStoreFailed('berkas sumber tidak tersalin utuh ke folder sementara')],
    'enkripsi gagal' => [function () {
        sebelumEnkripsiUjiSegel(fn () => throw new FileCipherFailed('uji'));

        return $this->sumber;
    }, new FileCipherFailed('uji')],
]);

it('berhenti menyalin berkas yang terlalu besar', function () {
    $galat = gagalUjiSegel(aliranUjiSegel([str_pad($this->isi, 12 * 1024 * 1024)]));

    expect($galat)->toBeInstanceOf(FileRejected::class)
        ->and($galat->reason)->toBe('lebih besar dari 10 MiB')
        ->and(AliranUjiSegel::$terbaca)->toBeLessThan(10 * 1024 * 1024 + 10_000)
        ->and(salinanPolosUjiSegel())->toBe([]);
});
