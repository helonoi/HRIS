<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Models\User;
use App\Modules\Core\Files\EncryptedFileVault;
use App\Modules\Core\Models\File;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

/** Satu-satunya cara menyimpan berkas. */
#[Bind(EncryptedFileVault::class)]
interface FileVault
{
    /**
     * Memeriksa jenis berkas dari isinya, mengenkripsinya, lalu menyimpannya beserta barisnya.
     *
     * Boleh dipanggil di dalam transaksi database: bila transaksi itu batal, berkasnya ikut dibuang.
     * Nama asli berkas tidak disimpan, dan berkas di $path tidak dihapus.
     *
     * @param  string  $path  Berkas biasa yang belum dienkripsi, misalnya hasil unggahan.
     * @param  class-string<Model>  $ownerType  Policy model ini yang menentukan siapa boleh membukanya.
     *
     * @throws InvalidArgumentException $ownerType bukan model, atau pengunggah belum tersimpan.
     * @throws FileRejected Berkasnya tidak bisa diterima. Alasannya boleh ditampilkan ke pengguna.
     * @throws RuntimeException Berkasnya gagal disimpan karena sebab lain.
     */
    public function store(string $path, string $ownerType, User $uploader): File;
}
