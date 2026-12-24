<?php

use App\Modules\Core\Contracts\FileRejected;
use App\Modules\Core\Files\FileChecker;

/** Berkas biasa yang tidak bisa dibuka. chmod 0000 tidak dipakai karena tidak menghalangi root. */
final class AliranUjiTakTerbaca
{
    /** @var resource|null Diisi PHP. */
    public $context;

    /** @return array{mode: int} */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0100644];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return false;
    }
}

beforeEach(fn () => stream_wrapper_register('uji-tak-terbaca', AliranUjiTakTerbaca::class));

afterEach(fn () => stream_wrapper_unregister('uji-tak-terbaca'));

// Perlu aplikasi yang menyala: Laravel mengubah warning PHP, yang memuat jalur, menjadi ErrorException.
it('menolak berkas tak terbaca dengan alasannya sendiri, bukan warning PHP', function () {
    $path = 'uji-tak-terbaca://surat-dokter-fiktif.pdf';
    expect(is_file($path))->toBeTrue();

    expect(fn () => new FileChecker()->check($path))
        ->toThrow(new FileRejected('tidak ada atau tidak bisa dibaca'));
});
