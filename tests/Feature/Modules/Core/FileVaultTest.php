<?php

// Semua berkas contoh disusun di sini byte demi byte. Tidak ada dokumen sungguhan.

use App\Models\User;
use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileStoreFailed;
use App\Modules\Core\Models\File;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_UJI_VAULT = 9971050505050005;
const NAMA_ASLI_UJI_VAULT = 'surat-dokter-'.NIK_UJI_VAULT.'.pdf';

function simpanUjiVault(): File
{
    return app(FileVault::class)->store(test()->sumber, User::class, test()->pengunggah);
}

function gagalUjiVault(Closure $aksi): Throwable
{
    try {
        $aksi();
    } catch (Throwable $galat) {
        return $galat;
    }

    throw new LogicException('Seharusnya gagal.');
}

/** @return array{baris: list<string>, disk: list<string>, polos: list<string>} `polos` di folder sementara PHP. */
function sisaUjiVault(): array
{
    $disk = test()->folder.'/disk';

    return [
        'baris' => DB::table('files')->orderBy('id')->pluck('uuid')->all(),
        'disk' => is_dir($disk) ? array_values(array_diff(scandir($disk), ['.', '..'])) : [],
        'polos' => array_values(array_filter(glob(sys_get_temp_dir().'/*'), fn (string $path): bool => is_file($path)
            && str_contains((string) @file_get_contents($path, length: 100_000), test()->penanda))),
    ];
}

const TANPA_SISA_UJI_VAULT = ['baris' => [], 'disk' => [], 'polos' => []];

/** Disk sungguhan yang penuh di tengah: sebagian berkas sudah tertulis saat gagal. */
function pasangDiskPenuhUjiVault(): void
{
    $akar = config('filesystems.disks.berkas');
    $adapter = new class($akar['root']) extends LocalFilesystemAdapter
    {
        public function writeStream(string $path, $contents, Config $config): void
        {
            $this->write($path, (string) fread($contents, 1000), $config);

            throw UnableToWriteFile::atLocation($path, 'disk penuh');
        }
    };
    Storage::set('berkas', new FilesystemAdapter(new Filesystem($adapter), $adapter, $akar));
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/hris-vault-uji-'.bin2hex(random_bytes(8));
    $this->sumber = "{$this->folder}/".NAMA_ASLI_UJI_VAULT;
    $this->penanda = bin2hex(random_bytes(16));
    // Lebih panjang dari dua potongan enkripsi.
    $this->isi = "%PDF-1.7\n".str_repeat("{$this->penanda}\n", 5_000)."%%EOF\n";
    $this->pengunggah = User::factory()->create();

    mkdir($this->folder);
    file_put_contents($this->sumber, $this->isi);
    config([
        'filesystems.disks.berkas.root' => "{$this->folder}/disk",
        'filesystems.encryption.key' => 'base64:'.base64_encode(random_bytes(32)),
        'logging.default' => 'single',
        'logging.channels.single.path' => "{$this->folder}/log",
    ]);
    // php.ini produksi sudah membuang argumen dari jejak; dinyalakan supaya tes ini benar-benar menguji kode.
    $this->abaikanArgumen = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->abaikanArgumen);
    Berkas::deleteDirectory($this->folder);
});

it('menyimpan berkas terenkripsi yang bisa dibuka lagi menjadi isi yang sama', function () {
    $file = simpanUjiVault();
    $baris = File::query()->sole();
    $sandi = fopen("{$this->folder}/disk/{$file->uuid}", 'rb');

    expect(sisaUjiVault())->toBe(['baris' => [$file->uuid], 'disk' => [$file->uuid], 'polos' => []])
        ->and(stream_get_contents($sandi))->not->toContain($this->penanda)->not->toContain('%PDF')
        ->and(rewind($sandi))->toBeTrue()
        ->and(implode('', iterator_to_array(app(FileCipher::class)->open($sandi, $baris->wrapped_key, $baris->uuid))) === $this->isi)->toBeTrue()
        ->and($file->id)->toBe($baris->id)
        ->and([$baris->type, $baris->size, $baris->owner_type, $baris->uploader_id, $baris->expires_at])
        ->toBe([FileType::Pdf, strlen($this->isi), User::class, $this->pengunggah->id, null]);
});

it('meneruskan alasan penolakan ke modul lain, tanpa sisa', function () {
    file_put_contents($this->sumber, "<script>{$this->penanda}</script>");
    $galat = gagalUjiVault(fn () => simpanUjiVault());

    // Hanya lewat class di Contracts, seperti yang boleh dipakai modul lain.
    expect($galat)->toBeInstanceOf(FileRejected::class)
        ->and($galat->reason)->toBe('isinya bukan PDF, JPEG, atau PNG')
        ->and(sisaUjiVault())->toBe(TANPA_SISA_UJI_VAULT);
});

it('menyimpan CSV hanya bila pemanggil mengizinkannya, dengan isi yang sama persis saat dibuka', function () {
    // BOM, CRLF, dan nol di depan tidak boleh berubah. NIK-nya berkode wilayah 99, yang tidak ada.
    file_put_contents($this->sumber, $isi = "\xEF\xBB\xBFno;nomor_induk;nik\r\n1;00123;".NIK_UJI_VAULT."\r\n2;{$this->penanda};\r\n");

    expect(gagalUjiVault(fn () => simpanUjiVault()))->toBeInstanceOf(FileRejected::class)
        ->and(sisaUjiVault())->toBe(TANPA_SISA_UJI_VAULT);

    $file = app(FileVault::class)->store($this->sumber, User::class, $this->pengunggah, allowed: [FileType::Csv]);
    $sandi = fopen("{$this->folder}/disk/{$file->uuid}", 'rb');

    expect(implode('', iterator_to_array(app(FileCipher::class)->open($sandi, $file->wrapped_key, $file->uuid))) === $isi)->toBeTrue()
        ->and([$file->refresh()->type, $file->size])->toBe([FileType::Csv, strlen($isi)]);
});

it('tidak meninggalkan apa pun bila gagal', function (Closure $siapkan, string $jenis, string $pesan) {
    $siapkan->call($this);
    $galat = gagalUjiVault(fn () => simpanUjiVault());

    expect($galat)->toBeInstanceOf($jenis)
        ->and($galat->getMessage())->toContain($pesan)->not->toContain($this->folder)
        ->and(sisaUjiVault())->toBe(TANPA_SISA_UJI_VAULT)
        ->and(DB::transactionLevel())->toBe(1);
})->with([
    'kunci salah' => [fn () => config(['filesystems.encryption.key' => 'rusak']), FileCipherFailed::class, 'FILES_KEY'],
    'database menolak' => [function () {
        $this->pengunggah = User::factory()->createQuietly(['id' => NIK_UJI_VAULT]);
    }, QueryException::class, 'files_uploader_id_check'],
    'listener membatalkan' => [function () {
        File::creating(fn (): bool => false);
    }, FileStoreFailed::class, 'barisnya dibatalkan'],
    'disk penuh di tengah' => [function () {
        pasangDiskPenuhUjiVault();
    }, FileStoreFailed::class, 'disk berkas tidak bisa ditulis'],
    'disk tidak bisa dibuat' => [function () {
        config(['filesystems.disks.berkas.root' => "{$this->sumber}/disk"]);
    }, FileStoreFailed::class, 'disk berkas tidak bisa ditulis'],
]);

it('membuang berkas dan barisnya bila COMMIT gagal, tanpa transaksi pemanggil', function () {
    // Keluar dari transaksi RefreshDatabase, yang lalu mengosongkan database sebelum tes berikutnya.
    DB::rollBack();
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    DB::statement('alter table files add constraint uji_vault_tunda unique (owner_type) deferrable initially deferred');
    $this->pengunggah = User::factory()->create();
    $utuh = simpanUjiVault();

    expect(gagalUjiVault(fn () => simpanUjiVault())->getMessage())->toContain('uji_vault_tunda')
        ->and(sisaUjiVault())->toBe(['baris' => [$utuh->uuid], 'disk' => [$utuh->uuid], 'polos' => []]);
});

it('membuang berkas dan barisnya bila transaksi pemanggil dibatalkan', function (Closure $simpan) {
    // Yang transaksinya sudah selesai tidak ikut terbuang.
    $utuh = simpanUjiVault();

    expect(fn () => DB::transaction(function () use ($simpan, $utuh) {
        $batal = $simpan();
        expect(sisaUjiVault()['disk'])->toHaveCount(2)->toContain($utuh->uuid, $batal->uuid);

        throw new LogicException('dibatalkan pemanggil');
    }))->toThrow(LogicException::class, 'dibatalkan pemanggil')
        ->and(sisaUjiVault())->toBe(['baris' => [$utuh->uuid], 'disk' => [$utuh->uuid], 'polos' => []]);
})->with([
    'langsung' => [fn () => simpanUjiVault()],
    'bersarang' => [fn () => DB::transaction(fn () => DB::transaction(fn () => simpanUjiVault()))],
]);

it('mencatat berkas yang gagal dibuang dengan uuid-nya saja, tanpa menutupi galat pemanggil', function () {
    $galat = gagalUjiVault(fn () => DB::transaction(function () {
        $jalur = "{$this->folder}/disk/".simpanUjiVault()->uuid;
        // Folder tidak bisa dihapus dengan unlink(), juga oleh root.
        unlink($jalur);
        mkdir($jalur);

        throw new LogicException('dibatalkan pemanggil');
    }));

    expect($galat->getMessage())->toBe('dibatalkan pemanggil')
        ->and(sisaUjiVault()['disk'])->toHaveCount(1)
        ->and(file_get_contents("{$this->folder}/log"))->toContain('ERROR', sisaUjiVault()['disk'][0])->not->toContain($this->folder);
});

it('tidak menaruh nama asli di database, disk, log, maupun jejak exception', function () {
    $file = simpanUjiVault();
    pasangDiskPenuhUjiVault();
    report($galat = gagalUjiVault(fn () => simpanUjiVault()));
    $argumen = array_column($galat->getTrace(), 'args', 'function')['store'];

    expect(file_get_contents("{$this->folder}/log"))->toContain('Penyimpanan berkas gagal')->not->toContain(NIK_UJI_VAULT)
        ->and(DB::scalar('select files::text from files'))->toContain($file->uuid)->not->toContain(NIK_UJI_VAULT)
        ->and(sisaUjiVault()['disk'])->toBe([$file->uuid])
        ->and(file_get_contents("{$this->folder}/disk/{$file->uuid}"))->not->toContain(NIK_UJI_VAULT)
        ->and($argumen[0])->toBeInstanceOf(SensitiveParameterValue::class)
        ->and($argumen[1])->toBeInstanceOf(SensitiveParameterValue::class);
});

it('menolak pemilik yang bukan model dan pengunggah yang belum tersimpan', function (string $pemilik, ?Closure $pengunggah) {
    $galat = gagalUjiVault(fn () => app(FileVault::class)->store($this->sumber, $pemilik, $pengunggah ? $pengunggah() : $this->pengunggah));

    expect($galat)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($galat->getMessage())->not->toContain(NIK_UJI_VAULT)
        ->and(sisaUjiVault())->toBe(TANPA_SISA_UJI_VAULT);
})->with([
    'teks' => [(string) NIK_UJI_VAULT, null],
    'bukan model' => [stdClass::class, null],
    'Model sendiri' => [Model::class, null],
    'pengunggah baru' => [User::class, fn () => User::factory()->make(['id' => NIK_UJI_VAULT])],
]);

it('memakai ejaan resmi nama pemilik dan id pengunggah yang tersimpan', function () {
    $id = $this->pengunggah->id;
    $this->pengunggah->id = $id + 1;

    $file = app(FileVault::class)->store($this->sumber, strtolower(User::class), $this->pengunggah);

    expect([$file->owner_type, $file->uploader_id])->toBe([User::class, $id]);
});
