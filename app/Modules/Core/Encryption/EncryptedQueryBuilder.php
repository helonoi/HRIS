<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use App\Modules\Core\Casts\EncryptedColumn;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LogicException;
use SensitiveParameter;

/**
 * Query milik model yang memakai HasEncryptedColumns. Internal modul Core. Menolak query yang menyebut
 * kolom terenkripsi sebelum dikirim, karena nilai polosnya akan sampai ke server database.
 *
 * Syaratnya diperiksa dari susunan query yang sudah jadi, bukan di setiap method where. Isi SQL mentah
 * tidak diperiksa, begitu pula DB::table() dan query milik model lain yang di-join ke tabel ini.
 */
final class EncryptedQueryBuilder extends Builder
{
    /** @var list<string> */
    private array $encryptedColumns = [];

    /** @param  list<string>  $columns */
    public function rejecting(array $columns): self
    {
        $this->encryptedColumns = $columns;

        return $this;
    }

    public function newQuery()
    {
        return new self($this->connection, $this->grammar, $this->processor)->rejecting($this->encryptedColumns);
    }

    /** Dilewati setiap query tepat sebelum disusun menjadi SQL. */
    public function applyBeforeQueryCallbacks()
    {
        parent::applyBeforeQueryCallbacks();
        self::checkConditions($this, $this->encryptedColumns);
    }

    /** Dilewati saat query ini dipasang ke query lain, misalnya oleh whereHas() dari model lain. */
    public function getBindings()
    {
        self::checkConditions($this, $this->encryptedColumns);

        return parent::getBindings();
    }

    /*
     * Semua method yang menulis nilai. Yang lain, misalnya increment() dan updateOrInsert(), memakai ini juga.
     */

    /** @param  array<mixed>  $values */
    public function insert(#[SensitiveParameter] array $values)
    {
        return parent::insert($this->checked($values));
    }

    /** @param  array<mixed>  $values */
    public function insertOrIgnore(#[SensitiveParameter] array $values)
    {
        return parent::insertOrIgnore($this->checked($values));
    }

    /**
     * @param  array<mixed>  $values
     * @return Collection<int, mixed>
     */
    public function insertReturning(#[SensitiveParameter] array $values, array $returning = ['*'])
    {
        return parent::insertReturning($this->checked($values), $returning);
    }

    /**
     * @param  array<mixed>  $values
     * @return Collection<int, mixed>
     */
    public function insertOrIgnoreReturning(#[SensitiveParameter] array $values, array $returning = ['*'], array|string|null $uniqueBy = null)
    {
        return parent::insertOrIgnoreReturning($this->checked($values), $returning, $uniqueBy);
    }

    /** @param  array<string, mixed>  $values */
    public function insertGetId(#[SensitiveParameter] array $values, $sequence = null)
    {
        $this->checked([$values]);

        return parent::insertGetId($values, $sequence);
    }

    /** @param  array<string, mixed>  $values */
    public function update(#[SensitiveParameter] array $values)
    {
        $this->checkRow($values);

        return parent::update($values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return Collection<int, mixed>
     */
    public function updateReturning(#[SensitiveParameter] array $values, array $returning = ['*'])
    {
        $this->checkRow($values);

        return parent::updateReturning($values, $returning);
    }

    /** @param  array<string, mixed>  $values */
    public function updateFrom(#[SensitiveParameter] array $values)
    {
        $this->checkRow($values);

        return parent::updateFrom($values);
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<mixed>|null  $update
     */
    public function upsert(#[SensitiveParameter] array $values, array|string $uniqueBy, #[SensitiveParameter] ?array $update = null)
    {
        // Kolom tanpa nilai memakai nilai dari $values, yang diperiksa tersendiri.
        $this->checkRow(Arr::mapWithKeys($update ?? [], fn (#[SensitiveParameter] mixed $value, int|string $key): array => is_int($key) ? [$value => null] : [$key => $value]));

        return parent::upsert($this->checked($values), $uniqueBy, $update);
    }

    /** @param  list<string>  $columns */
    private static function checkConditions(Builder $query, array $columns): void
    {
        // Subquery dari model lain membawa daftarnya sendiri.
        $columns = $query instanceof self && $query->encryptedColumns !== [] ? $query->encryptedColumns : $columns;

        // Urutan biasa hanya menyebut kolom. Yang membawa nilai hanya inOrderOf().
        $orders = array_filter([...$query->orders ?? [], ...$query->unionOrders ?? []], fn (array $order): bool => isset($order['values']));

        foreach ([...$query->wheres, ...$query->havings ?? [], ...$orders] as $condition) {
            $inner = $condition['query'] ?? null;

            // Builder biasa berasal dari model tanpa kolom terenkripsi, yang kolomnya bisa bernama sama.
            if ($inner instanceof Builder && $inner::class !== Builder::class) {
                self::checkConditions($inner, $columns);
            }

            if (in_array($condition['type'], ['Null', 'NotNull'], true)) {
                continue;
            }

            $names = array_filter(Arr::flatten(Arr::only($condition, ['column', 'columns', 'first', 'second'])), is_string(...));
            $values = Arr::flatten(Arr::only($condition, ['value', 'values']));

            foreach ($columns as $column) {
                if (array_any($names, fn (string $name): bool => self::mentions($name, $column))
                    || (array_any($names, fn (string $name): bool => self::mentions($name, EncryptedColumn::indexColumn($column)))
                        && ! array_all($values, fn (#[SensitiveParameter] mixed $value): bool => $value instanceof Expression || PiiCipher::isBlindIndex($value)))) {
                    self::reject($column);
                }
            }
        }

        foreach ($query->joins ?? [] as $join) {
            self::checkConditions($join, $columns);
        }
    }

    /**
     * @param  array<mixed>  $values  Satu baris baru, atau daftar baris baru.
     * @return array<mixed>
     */
    private function checked(#[SensitiveParameter] array $values): array
    {
        foreach (is_array(array_first($values)) ? $values : [$values] as $row) {
            // Di baris baru, kolom yang kosong sama dengan kolom yang tidak disebut.
            $this->checkRow(array_filter($row, fn (#[SensitiveParameter] mixed $value): bool => $value !== null));
        }

        return $values;
    }

    /**
     * Model menyimpan lewat sini juga, dan selalu mengirim ciphertext bersama index-nya.
     *
     * @param  array<mixed>  $row
     */
    private function checkRow(#[SensitiveParameter] array $row): void
    {
        foreach ($this->encryptedColumns as $column) {
            $values = array_filter($row, fn (int|string $name): bool => self::mentions((string) $name, $column), ARRAY_FILTER_USE_KEY);
            $indexes = array_filter($row, fn (int|string $name): bool => self::mentions((string) $name, EncryptedColumn::indexColumn($column)), ARRAY_FILTER_USE_KEY);

            if (count($values) !== count($indexes)
                || ! array_all($values, fn (#[SensitiveParameter] mixed $value): bool => $value === null || PiiCipher::isCiphertext($value))
                || ! array_all($indexes, fn (#[SensitiveParameter] mixed $value): bool => $value === null || PiiCipher::isBlindIndex($value))) {
                self::reject($column);
            }
        }
    }

    /** Sebagai kata utuh, supaya `tabel.nik`, `nik->x`, dan `NIK` ikut dikenali tetapi `nik_index` tidak. */
    private static function mentions(#[SensitiveParameter] string $name, string $column): bool
    {
        return preg_match('/(?<!\w)'.preg_quote($column, '/').'(?!\w)/i', $name) === 1;
    }

    private static function reject(string $column): never
    {
        throw new LogicException("Kolom {$column} terenkripsi, jadi query ini tidak dikirim. Cari dengan whereEncrypted(), dan ubah lewat save() di model.");
    }
}
