<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use SensitiveParameter;

/**
 * Jenis nomor pribadi yang dienkripsi, beserta aturan merapikan dan memeriksanya.
 *
 * Nilai case dan hasil normalize() ikut menentukan blind index. Mengubah salah satunya setelah ada
 * data tersimpan membuat data lama tidak ditemukan lagi.
 */
enum SensitiveValue: string
{
    case Nik = 'nik';

    /** Rekening bank di Indonesia. */
    case BankAccount = 'bank_account';

    /** BPJS Kesehatan. */
    case BpjsHealth = 'bpjs_health';

    /** BPJS Ketenagakerjaan. Nomor lama dari masa Jamsostek bisa memuat huruf. */
    case BpjsEmployment = 'bpjs_employment';

    /** Spasi, karakter kontrol, karakter tak terlihat, tanda hubung, koma, garis miring, dan kurung. */
    private const string SEPARATORS_EXCEPT_DOT = '#[\p{Z}\p{Cc}\p{Default_Ignorable_Code_Point}\-\x{2010}\x{2011},/()]+#u';

    /**
     * Bentuk baku untuk disimpan, atau null bila kosong.
     *
     * Menerima mixed, karena ?string diam-diam mengubah bilangan dari pemanggil tanpa strict_types.
     *
     * @throws InvalidSensitiveValue
     */
    public function normalize(#[SensitiveParameter] mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidSensitiveValue($this, 'harus berupa teks');
        }

        $text = preg_replace(self::SEPARATORS_EXCEPT_DOT, '', $value);

        if ($text === null) {
            throw new InvalidSensitiveValue($this, 'teksnya rusak, bukan UTF-8');
        }

        // Diperiksa selagi titiknya masih ada: 1234567890.0 akan menjadi nomor lain yang panjangnya sah.
        if (preg_match('/\.0{1,2}\.*\z/', $text) === 1) {
            throw new InvalidSensitiveValue($this, 'berakhiran .0 atau .00 dari Excel, isi ulang sebagai teks');
        }

        $text = strtoupper(str_replace('.', '', $text));

        if ($text === '') {
            return null;
        }

        // Bukan \d, supaya digit di luar ASCII tidak pernah lolos.
        [$pattern, $rule] = match ($this) {
            self::Nik => ['/\A[0-9]{16}\z/', 'harus tepat 16 angka'],
            self::BankAccount => ['/\A[0-9]{6,20}\z/', 'harus 6 sampai 20 angka'],
            self::BpjsHealth => ['/\A[0-9]{13}\z/', 'harus tepat 13 angka'],
            self::BpjsEmployment => ['/\A[0-9A-Z]{11}\z/', 'harus tepat 11 angka atau huruf A sampai Z'],
        };

        return preg_match($pattern, $text) === 1 ? $text : throw new InvalidSensitiveValue($this, $rule);
    }

    /** Bentuk baku untuk mencari. Null berarti tidak ada hasil, karena masukannya kosong atau salah format. */
    public function normalizeForSearch(#[SensitiveParameter] mixed $value): ?string
    {
        try {
            return $this->normalize($value);
        } catch (InvalidSensitiveValue) {
            return null;
        }
    }

    public function label(): string
    {
        return match ($this) {
            self::Nik => 'NIK',
            self::BankAccount => 'Nomor rekening',
            self::BpjsHealth => 'Nomor BPJS Kesehatan',
            self::BpjsEmployment => 'Nomor BPJS Ketenagakerjaan',
        };
    }
}
