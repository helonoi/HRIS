<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use App\Modules\Core\Casts\EncryptedColumn;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SensitiveParameter;

/**
 * Query Eloquent milik model yang memakai HasEncryptedColumns. Internal modul Core.
 *
 * Laravel hanya mengirim kolom tambahan yang disebut di increment() dan sejenisnya, jadi index-nya
 * ditambahkan di sini. AuditsSafely sudah menimpa increment() di model, sehingga tidak bisa di sana.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class EncryptedEloquentBuilder extends Builder
{
    /** @param  array<string, mixed>  $extra */
    public function increment($column, $amount = 1, #[SensitiveParameter] array $extra = [])
    {
        return $this->withIndexes($extra, fn (#[SensitiveParameter] array $extra) => parent::increment($column, $amount, $extra));
    }

    /** @param  array<string, mixed>  $extra */
    public function decrement($column, $amount = 1, #[SensitiveParameter] array $extra = [])
    {
        return $this->withIndexes($extra, fn (#[SensitiveParameter] array $extra) => parent::decrement($column, $amount, $extra));
    }

    public function incrementEach(array $columns, #[SensitiveParameter] array $extra = [])
    {
        return $this->withIndexes($extra, fn (#[SensitiveParameter] array $extra) => parent::incrementEach($columns, $extra));
    }

    public function decrementEach(array $columns, #[SensitiveParameter] array $extra = [])
    {
        return $this->withIndexes($extra, fn (#[SensitiveParameter] array $extra) => parent::decrementEach($columns, $extra));
    }

    /**
     * Method ini menyimpan dulu, baru mencari bila nomornya ganda. Pencarian itu tidak akan pernah
     * menemukan apa pun, jadi ditolak sebelum ada yang tersimpan.
     *
     * @param  array<string, mixed>  $attributes
     * @param  (Closure(): array<string, mixed>)|array<string, mixed>  $values
     */
    public function createOrFirst(#[SensitiveParameter] array $attributes = [], #[SensitiveParameter] Closure|array $values = [])
    {
        foreach (EncryptedColumn::columnsIn($this->model->getCasts()) as $column) {
            if (isset($attributes[$column])) {
                throw new LogicException("Kolom {$column} terenkripsi, jadi createOrFirst() tidak bisa mencarinya. Cari dengan whereEncrypted(), lalu simpan dengan create() bila belum ada.");
            }
        }

        return parent::createOrFirst($attributes, $values);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  Closure(array<string, mixed>): int  $write
     */
    private function withIndexes(#[SensitiveParameter] array $extra, Closure $write): int
    {
        $indexes = [];

        // Model yang belum tersimpan mengirim $extra apa adanya, belum lewat cast, dan mengenai semua baris.
        foreach ($this->model->exists ? EncryptedColumn::columnsIn($this->model->getCasts()) : [] as $column) {
            if (array_key_exists($column, $extra)) {
                // Dari ciphertext yang dikirim, karena listener bisa mengubah atribut modelnya sesudah itu.
                $value = $extra[$column] === null ? null : new PiiCipher()->decrypt($extra[$column]);
                $indexes[EncryptedColumn::indexColumn($column)] = EncryptedColumn::searchIndex($this->model, $column, $value);
            }
        }

        $affected = $write([...$extra, ...$indexes]);

        // Tanpa ini, save() berikutnya mengirim dan mencatat index sekali lagi. Yang diubah listener dibiarkan.
        $this->model->syncOriginalAttributes(array_keys(array_intersect_assoc($indexes, $this->model->getAttributes())));

        return $affected;
    }
}
