<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Services\DatabaseRegulationBrackets;
use App\Modules\Core\ValueObjects\Rupiah;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;
use InvalidArgumentException;

/**
 * Membaca tabel tarif berlapis dari parameter regulasi, menurut nominal dan tanggal berlaku.
 *
 * Satu tabel adalah semua kode `<tabel>.<angka>`, misalnya `contoh.tabel.01` dan `contoh.tabel.02`
 * untuk tabel `contoh.tabel`. Kedua batas lapis termasuk di dalam lapisnya, dan lapis berikutnya
 * mulai satu rupiah di atasnya. Bentuk tabel diperiksa setiap kali dibaca.
 *
 * Yang menjadi tanggung jawab pemanggil:
 * - Membulatkan nominal ke rupiah bulat sebelum memanggil. Aturannya berbeda menurut jenis
 *   penghasilan, dan layanan ini tidak mengetahuinya.
 * - Menyebut `$boundUnit`, yaitu isi kolom `satuan_batas` tabelnya, persis. Gunanya supaya salah
 *   tabel gagal, bukan menghasilkan angka. Itu satuan tabelnya, bukan periode nominalnya.
 *
 * Aturan tanggal sama dengan RegulationParameter: dipakai seperti tertulis, dan jamnya harus 00:00:00.
 */
#[Bind(DatabaseRegulationBrackets::class)]
interface RegulationBrackets
{
    /**
     * Lapis yang memuat seluruh nominal, untuk tarif yang dikenakan sekaligus.
     *
     * @throws RegulationBracketFailed Tabel tidak ada atau rusak, atau tidak bisa menjawab permintaannya.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function bracketFor(string $table, Rupiah $amount, DateTimeInterface $date, string $boundUnit): RegulationBracket;

    /**
     * Setiap lapis dikenakan hanya atas bagian nominal yang jatuh di lapis itu. Hasilnya tidak dibulatkan.
     *
     * @throws RegulationBracketFailed Tabel tidak ada atau rusak, atau tidak bisa menjawab permintaannya.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function calculateByBracket(string $table, Rupiah $amount, DateTimeInterface $date, string $boundUnit): RegulationBracketCalculation;
}
