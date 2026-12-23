<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Services\DatabaseRegulationParameter;
use Brick\Math\BigDecimal;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Satu-satunya jalan membaca angka regulasi, menurut kode dan tanggal berlaku.
 *
 * Yang dipakai adalah tanggal yang tertulis di objek, tanpa konversi zona waktu. Jamnya harus
 * 00:00:00: tengah malam 1 Januari WIB masih 31 Desember di UTC, sehingga objek yang sempat
 * dikonversi bisa memakai tarif tahun yang salah.
 */
#[Bind(DatabaseRegulationParameter::class)]
interface RegulationParameter
{
    /**
     * Nilainya tanpa satuan: 4% dikembalikan sebagai 4, bukan 0.04. Untuk menghitung uang,
     * sebaiknya pakai entryFor() dan periksa satuannya.
     *
     * @throws RegulationParameterNotFound Kode tidak ada, atau tidak berlaku pada tanggal itu.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     * @throws UnexpectedValueException Lebih dari satu baris berlaku pada tanggal itu.
     */
    public function valueFor(string $code, DateTimeInterface $date): BigDecimal;

    /**
     * @throws RegulationParameterNotFound Kode tidak ada, atau tidak berlaku pada tanggal itu.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     * @throws UnexpectedValueException Lebih dari satu baris berlaku pada tanggal itu.
     */
    public function entryFor(string $code, DateTimeInterface $date): RegulationParameterEntry;
}
