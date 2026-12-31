<?php

declare(strict_types=1);

namespace App\Modules\Core\Casts;

use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Core\Encryption\EncryptedQueryBuilder;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Encryption\PiiDecryptionFailed;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * Cast untuk kolom terenkripsi, dipasang lewat EncryptedColumn::of() di model yang memakai trait
 * HasEncryptedColumns. Blind index-nya ikut terisi di kolom berakhiran `_index`.
 *
 * @implements CastsAttributes<string, mixed>
 */
final readonly class EncryptedColumn implements CastsAttributes, ComparesCastableAttributes
{
    private SensitiveValue $type;

    /** Laravel mengirim parameter cast sebagai teks. */
    public function __construct(string $type)
    {
        $this->type = SensitiveValue::from($type);
    }

    public static function of(SensitiveValue $type): string
    {
        return self::class.':'.$type->value;
    }

    public static function indexColumn(string $column): string
    {
        return "{$column}_index";
    }

    /**
     * @param  array<string, mixed>  $casts
     * @return list<string>
     */
    public static function columnsIn(array $casts): array
    {
        return array_keys(array_filter($casts, fn (mixed $cast): bool => is_string($cast) && str_starts_with($cast, self::class.':')));
    }

    /** Blind index untuk mencari di kolom ini. Null berarti tidak ada hasil, karena masukannya kosong atau salah format. */
    public static function searchIndex(Model $model, #[SensitiveParameter] string $column, #[SensitiveParameter] mixed $value): ?string
    {
        $casts = $model->getCasts();
        $columns = self::columnsIn($casts);

        // Nama kolomnya tidak diulang di pesan, karena bisa saja tertukar dengan nomor yang dicari.
        if (! in_array($column, $columns, true)) {
            throw new LogicException('whereEncrypted() dipanggil dengan kolom yang salah di '.$model::class.'. Kolom terenkripsinya: '.implode(', ', $columns).'.');
        }

        $type = SensitiveValue::from(Str::after($casts[$column], ':'));

        return self::index($type, $type->normalizeForSearch($value));
    }

    private static function index(SensitiveValue $type, #[SensitiveParameter] ?string $normalized): ?string
    {
        return $normalized === null ? null : new PiiCipher()->blindIndex($type->value, $type->indexForm($normalized));
    }

    public function get(Model $model, string $key, #[SensitiveParameter] mixed $value, #[SensitiveParameter] array $attributes): ?string
    {
        self::requireTrait($model, $key);

        return $value === null ? null : new PiiCipher()->decrypt($value);
    }

    /** @return array<string, ?string> */
    public function set(Model $model, string $key, #[SensitiveParameter] mixed $value, #[SensitiveParameter] array $attributes): array
    {
        self::requireTrait($model, $key);

        $normalized = $this->type->normalize($value);

        return [
            $key => $normalized === null ? null : new PiiCipher()->encrypt($normalized),
            self::indexColumn($key) => self::index($this->type, $normalized),
        ];
    }

    /** Ciphertext selalu berbeda, jadi yang dibandingkan isinya. */
    public function compare(Model $model, string $key, #[SensitiveParameter] mixed $firstValue, #[SensitiveParameter] mixed $secondValue): bool
    {
        if ($firstValue === null || $secondValue === null) {
            return $firstValue === $secondValue;
        }

        $cipher = new PiiCipher;

        try {
            return $cipher->decrypt($firstValue) === $cipher->decrypt($secondValue);
        } catch (PiiDecryptionFailed) {
            // Dianggap berubah, supaya nilai lama yang rusak bisa ditimpa, juga dengan nomor yang sama.
            return false;
        }
    }

    /** Query untuk model ini, yang menolak kolom terenkripsinya. */
    public static function queryFor(Model $model): EncryptedQueryBuilder
    {
        $connection = $model->getConnection();

        return new EncryptedQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor())
            ->rejecting(self::columnsIn($model->getCasts()));
    }

    /** Tanpa trait, kolom index tidak tersembunyi dan bisa diisi langsung. */
    private static function requireTrait(Model $model, string $key): void
    {
        if (($model->getCasts()[self::indexColumn($key)] ?? null) !== BlindIndexColumn::class) {
            throw new LogicException($model::class.' harus memakai trait '.HasEncryptedColumns::class.", dan cast kolom {$key} harus ditulis di casts().");
        }
    }
}
