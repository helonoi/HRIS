<?php

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File as Berkas;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @return list<string> Method HTTP yang diterima sebuah route untuk alamat di bawah /storage. */
function ruteStorageUji(): array
{
    return array_values(array_filter(['GET', 'PUT'], function (string $method): bool {
        try {
            return (bool) Route::getRoutes()->match(Request::create('/storage/contoh.pdf', $method));
        } catch (NotFoundHttpException) {
            return false;
        }
    }));
}

beforeEach(function () {
    $this->akarAsli = config('filesystems.disks.berkas.root');
    $this->akarSementara = sys_get_temp_dir().'/hris-disk-uji-'.bin2hex(random_bytes(8));

    // Pengaturan lainnya tetap yang asli. Bukan Storage::fake(), yang menulis ke storage/ dan mengganti pengaturannya.
    config()->set('filesystems.disks.berkas.root', $this->akarSementara);
});

afterEach(function () {
    Berkas::deleteDirectory($this->akarSementara);
});

it('tidak punya route di /storage', function () {
    expect(ruteStorageUji())->toBe([]);

    // Pembanding: route-nya memang terdeteksi bila `serve` menyala lagi.
    config()->set('filesystems.disks.local.serve', true);
    (new FilesystemServiceProvider(app()))->boot();

    expect(ruteStorageUji())->toBe(['GET', 'PUT']);
});

it('tidak menyalakan serve di disk mana pun, dan disk berkas tidak punya url', function () {
    $dilayani = array_filter(config('filesystems.disks'), fn (array $disk): bool => (bool) ($disk['serve'] ?? false));

    expect(array_keys($dilayani))->toBe([])
        ->and(config('filesystems.disks.berkas'))->toBeArray()->not->toHaveKeys(['serve'])->not->toHaveKeys(['url']);
});

it('menolak membuat alamat sementara untuk disk berkas', function () {
    $disk = Storage::disk('berkas');

    expect(fn () => $disk->temporaryUrl('contoh', now()->addMinute()))->toThrow(RuntimeException::class, 'does not support')
        ->and(fn () => $disk->temporaryUploadUrl('contoh', now()->addMinute()))->toThrow(RuntimeException::class, 'does not support');
});

it('menyimpan disk berkas terpisah dari disk lain dan dari folder publik', function () {
    $lain = array_column(array_diff_key(config('filesystems.disks'), ['berkas' => true]), 'root');
    $bertumpuk = array_filter([...$lain, ...config('filesystems.links'), public_path()], fn (string $akar): bool => str_starts_with($this->akarAsli.'/', $akar.'/')
        || str_starts_with($akar.'/', $this->akarAsli.'/'));

    expect($lain)->toHaveCount(2)->and($this->akarAsli)->toStartWith(storage_path().'/')->and($bertumpuk)->toBe([]);
});

it('melempar exception bila gagal menulis ke disk berkas', function (Closure $isi) {
    $disk = Storage::disk('berkas');
    expect($disk)->toBeInstanceOf(Filesystem::class)
        ->and($disk->put('bisa', $isi()))->toBeTrue()
        ->and($disk->get('bisa'))->toBe('isi fiktif');

    // Sasarannya sudah berupa folder, jadi penulisan gagal untuk semua pengguna, termasuk root.
    $disk->makeDirectory('sasaran');

    expect(fn () => $disk->put('sasaran', $isi()))->toThrow(UnableToWriteFile::class);
})->with([
    'teks' => [fn () => 'isi fiktif'],
    'aliran' => [function () {
        $aliran = tmpfile();
        fwrite($aliran, 'isi fiktif');
        rewind($aliran);

        return $aliran;
    }],
]);
