<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use SensitiveParameter;

/**
 * Jenis nomor sensitif yang dienkripsi, beserta aturan merapikan dan memeriksanya.
 *
 * Nilai case, hasil normalize(), dan hasil indexForm() ikut menentukan blind index. Mengubah salah satunya setelah ada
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

    /** NPWP yang bukan NIK. Bentuk 15 digit masih tertulis di dokumen lama. */
    case Npwp = 'npwp';

    /** Nomor perkara atau surat pemeriksaan. Bentuknya tidak seragam, jadi disimpan seperti aslinya. */
    case CaseNumber = 'case_number';

    /** Nomor sementara dari DJP dan nomor nol, yang dipakai bersama oleh orang yang nomornya belum ada. */
    private const array PLACEHOLDERS = ['9990000000999000', '0000000000000000'];

    /** Spasi, karakter kontrol, karakter tak terlihat, tanda hubung, garis miring, dan kurung. Belum titik dan koma. */
    private const string SEPARATORS_EXCEPT_DECIMAL = '#[\p{Z}\p{Cc}\p{Default_Ignorable_Code_Point}\-\x{2010}\x{2011}/()]+#u';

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

        if ($this === self::CaseNumber) {
            return $this->normalizeCaseNumber($value);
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
            // Hasilnya juga, karena yang tersimpan dirapikan lagi saat index-nya dihitung ulang, dan satu yang ditolak
            // membatalkan semuanya. Contohnya X00991-2 X00993-4, yang menjadi X009912X009934.
            in_array($this, [self::Passport, self::ResidencePermit], true) && self::holdsSeveralAccounts($text) => 'berisi lebih dari satu nomor, isi satu nomor saja',
            in_array($this, [self::Nik, self::Npwp], true) && in_array($this->indexForm($text), self::PLACEHOLDERS, true) => $this === self::Nik
                ? 'ini bukan NIK karyawan, isi NIK yang sebenarnya'
                : 'ini bukan NPWP karyawan, kosongkan saja',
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

        return $reason === null && preg_match($pattern, $text) === 1 ? $text : throw new InvalidSensitiveValue($this, $reason ?? $rule);
    }

    /** Hanya tanda hubung, spasi, dan karakter tak terlihat yang dirapikan. Aturan jenis lain tidak berlaku di sini. */
    private function normalizeCaseNumber(#[SensitiveParameter] string $value): ?string
    {
        $text = preg_replace(['/\p{Default_Ignorable_Code_Point}+/u', '/\p{Pd}/u', '/[\p{Z}\p{Cc}]+/u'], ['', '-', ' '], $value);

        if ($text === null) {
            throw new InvalidSensitiveValue($this, 'teksnya rusak, bukan UTF-8');
        }

        $text = trim($text, ' ');

        if ($text === '') {
            return null;
        }

        $reason = match (true) {
            // Bukan \w dan \d, supaya huruf dan angka di luar ASCII tidak pernah lolos.
            preg_match('#\A[0-9A-Za-z .,/():-]+\z#', $text) !== 1 => 'hanya boleh berisi huruf, angka, spasi, dan tanda . , / - ( ) :',
            strlen($text) > 100 => 'lebih dari 100 karakter',
            preg_match('/[0-9]/', $text) !== 1 => 'tidak memuat angka',
            default => null,
        };

        return $reason === null ? $text : throw new InvalidSensitiveValue($this, $reason);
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

    /**
     * Bentuk untuk menghitung blind index, dari hasil normalize(). NPWP 15 digit sama dengan nol ditambah nomor itu
     * (PMK 112/PMK.03/2022 Pasal 7 ayat (2)), jadi keduanya harus saling ditemukan. Nomor perkara ditemukan tanpa
     * membedakan besar huruf dan pemisahnya, tetapi 1/23 dan 12/3 tetap berbeda.
     */
    public function indexForm(#[SensitiveParameter] string $normalized): string
    {
        if ($this === self::CaseNumber) {
            return trim((string) preg_replace('/[^0-9A-Z]+/', ' ', strtoupper($normalized)));
        }

        return $this === self::Npwp && strlen($normalized) === 15 ? "0{$normalized}" : $normalized;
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
            self::CaseNumber => 'Nomor perkara',
        };
    }
}
