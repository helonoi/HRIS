<?php

declare(strict_types=1);

namespace App\Modules\Core\Casts;

use App\Modules\Core\ValueObjects\Rupiah;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Cast untuk kolom uang `bigint`. String ditolak saat menulis: masukan pengguna diubah dulu lewat
 * Rupiah::of() supaya kesalahan formatnya ketahuan di tempat asalnya.
 *
 * @implements CastsAttributes<Rupiah, Rupiah|int>
 */
final class RupiahCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Rupiah
    {
        return $value === null ? null : Rupiah::of($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return self::toDatabase($value, $key);
    }

    /**
     * Dipisah dari set() karena PHPDoc di sana menjanjikan Rupiah|int, padahal nilai yang datang saat
     * aplikasi berjalan bisa apa saja.
     */
    private static function toDatabase(mixed $value, string $key): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof Rupiah => $value->toInt(),
            is_int($value) => $value,
            default => throw new InvalidArgumentException("Kolom {$key} hanya menerima Rupiah, int, atau null."),
        };
    }
}
