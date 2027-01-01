<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Models\User;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Files\EncryptedFileVault;
use App\Modules\Core\Models\File;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use RuntimeException;

/** Satu-satunya cara menyimpan, membuka, dan menghapus berkas. */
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
     * @param  ?DateTimeInterface  $expiresAt  Mulai waktu ini berkas tidak bisa dibuka, lalu isinya dibuang seperti
     *                                         di delete(). Zona waktunya bebas, dan pecahan detiknya diabaikan.
     * @param  non-empty-list<FileType>  $allowed  Jenis yang diterima. Yang lain ditolak, walau bisa dikenali.
     *
     * @throws InvalidArgumentException $ownerType bukan model, pengunggah belum tersimpan, atau waktu
     *                                  kedaluwarsanya sudah lewat.
     * @throws FileRejected Berkasnya tidak bisa diterima. Alasannya boleh ditampilkan ke pengguna.
     * @throws RuntimeException Berkasnya gagal disimpan karena sebab lain.
     */
    public function store(string $path, string $ownerType, User $uploader, ?DateTimeInterface $expiresAt = null, array $allowed = FileType::DOCUMENTS): File;

    /**
     * Memeriksa hak pembaca lewat policy pemilik berkas, memeriksa keutuhan seluruh isinya, mencatat
     * aksesnya, baru menyerahkan isinya. Setiap panggilan menghasilkan satu catatan, juga bila isinya
     * tidak jadi dibaca.
     *
     * Panggil di luar transaksi database pemanggil, seperti AccessLogger: transaksi yang batal ikut
     * menghapus catatannya. Exception-nya diperiksa sesuai urutan di bawah; biarkan lewat, karena
     * Laravel mengubahnya menjadi jawaban 404, 403, 404, dan 500.
     *
     * @param  ?User  $reader  Orang yang memerintahkan, juga bila yang membaca adalah aplikasi. `null` untuk tamu.
     *
     * @throws ModelNotFoundException Berkasnya tidak ada, atau pembacanya berhak tetapi berkasnya
     *                                kedaluwarsa atau sudah dihapus.
     * @throws AuthorizationException Pembacanya tamu atau tidak berhak.
     * @throws RuntimeException Berkasnya rusak, kuncinya salah, atau aksesnya gagal dicatat.
     */
    public function open(string $uuid, ?User $reader, AccessAction $action = AccessAction::View): OpenedFile;

    /**
     * Menutup akses ke berkas seketika. Isi dan kuncinya dibuang tugas terjadwal, paling lama sekitar
     * satu jam kemudian, sedangkan barisnya tetap ada. Tidak bisa dibatalkan setelah transaksinya selesai.
     *
     * Haknya tidak diperiksa di sini: modul pemanggil wajib memeriksa bahwa pelakunya berhak dan berkasnya
     * memang milik data yang sedang diubah, lalu mencatat pelakunya. Jangan meneruskan uuid dari request
     * begitu saja.
     *
     * Boleh dipanggil di dalam transaksi database: bila transaksi itu batal, berkasnya tidak jadi
     * terhapus. Boleh dipanggil lagi untuk berkas yang sudah dihapus. Unduhan yang sudah dimulai tetap
     * selesai.
     *
     * @throws ModelNotFoundException Berkasnya tidak pernah ada.
     */
    public function delete(string $uuid): void;
}
