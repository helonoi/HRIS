<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use OwenIt\Auditing\Contracts\Auditable;

/** Menentukan nilai mana yang boleh masuk catatan audit. Internal modul Core. */
final class AuditMask
{
    public const string MASK = '[BERUBAH]';

    /** Tanpa empat digit berturut-turut, supaya NIK tidak bisa terselip sebagai nama. */
    private const string NAME_PATTERN = '/^(?!.*\d{4})[a-z_]\w*$/iD';

    /**
     * Cast bawaan Laravel (Model::$primitiveCastTypes) yang menyimpan satu nilai apa adanya, tanpa
     * parameternya. Cast JSON tidak termasuk, karena isinya bebas dan tidak bisa diperiksa per kolom.
     */
    private const array SAFE_CASTS = [
        'bool', 'boolean', 'date', 'datetime', 'decimal', 'double', 'float', 'immutable_date', 'immutable_datetime',
        'int', 'integer', 'real', 'string', 'timestamp',
    ];

    /**
     * 13 digit atau lebih, juga bila dipisah spasi, titik, atau strip jenis apa pun (termasuk spasi tanpa
     * putus dan karakter tak terlihat), dan juga digit selain ASCII. Tanggal dengan jam lolos karena titik
     * dua memutus deretnya. Yang ikut tersamarkan: dua tanggal berdampingan, dan jam yang ditulis bertitik.
     */
    private const string LONG_NUMBER_PATTERN = '/\p{N}(?:[\s\p{Z}\p{C}\p{Pd}\x{2212}.]*+\p{N}){12}/u';

    /**
     * Nilai null ikut disamarkan, supaya kolom kosong dan terisi terlihat sama.
     *
     * @return array<string, scalar|null>
     */
    public static function values(Auditable&Model $model, mixed $values): array
    {
        $allowed = self::allowedColumns($model);
        $safe = [];

        foreach ((array) $values as $name => $value) {
            $recordable = in_array($name, $allowed, true)
                && ($value === null || is_scalar($value))
                && ! self::looksProtected($value)
                && ! self::hasLongNumber($value);

            $safe[self::isName((string) $name) ? $name : self::MASK] = $recordable ? $value : self::MASK;
        }

        return $safe;
    }

    /** @return list<string> Isi daftar izin tanpa kolom sensitif yang salah dimasukkan. */
    public static function allowedColumns(Auditable&Model $model): array
    {
        // Diperiksa juga di instance baru, karena makeVisible() dan mergeCasts() mengubah instance ini saja.
        return array_values(array_filter(
            $model->getAuditInclude(),
            fn (string $column): bool => ! self::isSensitive($model, $column) && ! self::isSensitive(new $model, $column),
        ));
    }

    public static function isName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    private static function isSensitive(Model $model, string $column): bool
    {
        return in_array($column, $model->getHidden(), true)
            || ($model->getVisible() !== [] && ! in_array($column, $model->getVisible(), true))
            || ! self::isSafeCast($model->getCasts()[$column] ?? null);
    }

    /** Selain yang dikenal aman di sini, cast dianggap sensitif: RupiahCast, encrypted, hashed, dan yang belum dikenal. */
    private static function isSafeCast(?string $cast): bool
    {
        // Bukan class_exists(): nama class tidak membedakan huruf, jadi `datetime` terbaca sebagai class DateTime.
        return $cast === null
            || in_array(explode(':', $cast, 2)[0], self::SAFE_CASTS, true)
            || (enum_exists($cast) && ! is_subclass_of($cast, Castable::class));
    }

    /** Jaring terakhir untuk ciphertext Laravel dan hash hex (bentuk umum blind index) di kolom yang diizinkan. */
    private static function looksProtected(mixed $value): bool
    {
        return is_string($value)
            && (Encrypter::appearsEncrypted($value) || preg_match('/^[0-9a-f]{32,}$/iD', $value) === 1);
    }

    /** NIK dan nomor KK terdiri dari 16 digit, NPWP 15 atau 16, dan nomor BPJS 13. */
    private static function hasLongNumber(string|int|float|bool|null $value): bool
    {
        // (string) memotong angka pecahan yang besar menjadi 9.97E+15, padahal yang tersimpan lewat JSON lengkap.
        $text = is_float($value) ? (string) json_encode($value) : (string) $value;

        // Bukan `=== 1`: teks yang tidak bisa diperiksa, misalnya UTF-8 yang rusak, ikut disamarkan.
        return preg_match(self::LONG_NUMBER_PATTERN, $text) !== 0;
    }
}
