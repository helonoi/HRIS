<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use SensitiveParameter;

/**
 * Jenis nomor pribadi yang dienkripsi, beserta aturan merapikan dan memeriksanya.
 *
 * Nilai case dan hasil normalizeForSearch() menentukan blind index. Mengubah salah satunya setelah ada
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

    /** Paspor negara mana pun, jadi bentuknya longgar. */
    case Passport = 'passport';

    /** Izin tinggal WNA, misalnya KITAS atau KITAP. */
    case ResidencePermit = 'residence_permit';

    /** Boleh 15 digit seperti di kartu lama. Bentuk 16 digitnya adalah nol ditambah nomor itu. */
    case Npwp = 'npwp';

    /** Spasi, karakter kontrol, karakter tak terlihat, tanda hubung, garis miring, dan kurung. Belum titik dan koma. */
    private const string SEPARATORS_EXCEPT_DECIMAL = '#[\p{Z}\p{Cc}\p{Default_Ignorable_Code_Point}\-\x{2010}\x{2011}/()]+#u';

    /** NPWP sementara dari DJP untuk siapa pun yang belum punya NPWP. */
    private const string TEMPORARY_NPWP = '9990000000999000';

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

        $text = preg_replace(self::SEPARATORS_EXCEPT_DECIMAL, '', $value);

        if ($text === null) {
            throw new InvalidSensitiveValue($this, 'teksnya rusak, bukan UTF-8');
        }

        // Diperiksa selagi titik dan komanya masih ada: 1234567890.0 akan menjadi nomor lain yang panjangnya sah.
        if (preg_match('/([.,])0{1,2}[.,]*\z/', $text, $suffix) === 1) {
            throw new InvalidSensitiveValue($this, "berakhiran {$suffix[1]}0 atau {$suffix[1]}00 dari Excel, isi ulang sebagai teks");
        }

        $decimalText = $text;
        $text = strtoupper(str_replace(['.', ','], '', $text));

        if ($text === '') {
            return null;
        }

        $reason = match (true) {
            // Dihitung dari teks asli, karena tanpa pemisah dua nomor menyatu menjadi satu nomor.
            in_array($this, [self::BankAccount, self::Passport, self::ResidencePermit], true) && self::holdsSeveralAccounts($value) => 'berisi lebih dari satu nomor, isi satu '.($this === self::BankAccount ? 'rekening' : 'nomor').' saja',
            in_array($this, [self::Nik, self::BankAccount, self::BpjsHealth, self::Npwp], true) => null,
            preg_match('/[0-9]/', $text) !== 1 => 'tidak memuat angka',
            // Tanda minus pangkatnya sudah terbuang sebagai tanda hubung.
            preg_match('/\A[.,]*[0-9]+[.,][0-9]+E[0-9]+[.,]*\z/i', $decimalText) === 1 => 'berupa notasi ilmiah dari Excel, isi ulang sebagai teks',
            str_contains($text, 'XXX') => 'disamarkan dengan huruf X, isi nomor lengkapnya',
            default => null,
        };

        // Bukan \d, supaya digit di luar ASCII tidak pernah lolos.
        [$pattern, $rule] = match ($this) {
            self::Nik => ['/\A[0-9]{16}\z/', 'harus tepat 16 angka'],
            self::BankAccount => ['/\A[0-9]{6,20}\z/', 'harus 6 sampai 20 angka'],
            self::BpjsHealth => ['/\A[0-9]{13}\z/', 'harus tepat 13 angka'],
            self::BpjsEmployment => ['/\A[0-9A-Z]{11}\z/', 'harus tepat 11 angka atau huruf A sampai Z'],
            self::Passport => ['/\A[0-9A-Z]{5,20}\z/', 'harus 5 sampai 20 angka atau huruf A sampai Z'],
            self::ResidencePermit => ['/\A[0-9A-Z]{5,30}\z/', 'harus 5 sampai 30 angka atau huruf A sampai Z'],
            self::Npwp => ['/\A[0-9]{15,16}\z/', 'harus 15 atau 16 angka'],
        };

        if ($reason !== null || preg_match($pattern, $text) !== 1) {
            throw new InvalidSensitiveValue($this, $reason ?? $rule);
        }

        // Dipakai bersama oleh banyak orang, jadi orang kedua akan ditolak dengan pesan "sudah dipakai" yang membingungkan.
        $placeholder = match ($this) {
            self::Nik => 'ini bukan NIK karyawan, isi NIK yang sebenarnya',
            self::Npwp => 'ini bukan NPWP karyawan, kosongkan saja',
            default => null,
        };

        if ($placeholder !== null && ($text === self::TEMPORARY_NPWP || trim($text, '0') === '')) {
            throw new InvalidSensitiveValue($this, $placeholder);
        }

        return $text;
    }

    /**
     * Bentuk baku untuk mencari dan untuk blind index. Sama dengan normalize(), kecuali NPWP yang selalu 16 digit.
     * Null berarti tidak ada hasil, karena masukannya kosong atau salah format.
     */
    public function normalizeForSearch(#[SensitiveParameter] mixed $value): ?string
    {
        try {
            $normalized = $this->normalize($value);

            return $this === self::Npwp && $normalized !== null ? str_pad($normalized, 16, '0', STR_PAD_LEFT) : $normalized;
        } catch (InvalidSensitiveValue) {
            return null;
        }
    }

    private static function holdsSeveralAccounts(#[SensitiveParameter] string $value): bool
    {
        if (preg_match_all('/[0-9]{6,}/', $value) >= 2) {
            return true;
        }

        // Satu tanda setiap kali, supaya 1234,567,890 / 0987,654,321 ketahuan dan 123,456,789,012 tetap satu nomor.
        foreach (['#/#', '/,/', '/\R/u'] as $separator) {
            $accounts = array_filter(
                preg_split($separator, $value),
                fn (#[SensitiveParameter] string $part) => preg_match_all('/[0-9]/', $part) >= 6,
            );

            if (count($accounts) >= 2) {
                return true;
            }
        }

        return false;
    }

    public function label(): string
    {
        return match ($this) {
            self::Nik => 'NIK',
            self::BankAccount => 'Nomor rekening',
            self::BpjsHealth => 'Nomor BPJS Kesehatan',
            self::BpjsEmployment => 'Nomor BPJS Ketenagakerjaan',
            self::Passport => 'Nomor paspor',
            self::ResidencePermit => 'Nomor izin tinggal',
            self::Npwp => 'NPWP',
        };
    }
}
