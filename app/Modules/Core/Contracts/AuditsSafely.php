<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Enums\AuditEvent;
use App\Modules\Core\Services\AuditMask;
use App\Modules\Core\Services\AuditWriter;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Str;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Audit;
use SensitiveParameter;
use Throwable;

/**
 * Mencatat perubahan model ke tabel `audits` tanpa nilai sensitif. Dipakai bersama interface
 * OwenIt\Auditing\Contracts\Auditable, dengan dua daftar di model:
 *
 * - `protected array $auditInclude` (wajib): kolom yang nilainya boleh dicatat, boleh `[]`. Kolom lain
 *   hanya tercatat sebagai `[BERUBAH]`. Kolom $hidden, terenkripsi, di-hash, atau ber-cast selain
 *   cast bawaan Laravel dan enum (misalnya RupiahCast) tetap disamarkan walau tercantum. Jangan
 *   mencantumkan blind index atau teks bebas: isinya tidak selalu bisa dikenali.
 * - `protected array $auditExclude` (opsional): kolom yang tidak tercatat sama sekali.
 *
 * Audit ditulis dalam satu transaksi dengan perubahannya. Bila gagal, perubahannya batal dan model
 * kembali ke keadaan sebelum disimpan.
 *
 * Tidak tercatat: saveQuietly() dan sejenisnya, withoutAuditing(), attach() dan sync() biasa (pakai
 * auditAttach() dan auditSync()), serta perubahan lewat query builder.
 *
 * @phpstan-require-extends Model
 *
 * @phpstan-require-implements \OwenIt\Auditing\Contracts\Auditable
 */
trait AuditsSafely
{
    use Auditable {
        auditAttach as private packageAuditAttach;
        auditDetach as private packageAuditDetach;
        auditSync as private packageAuditSync;
        getUpdatedEventAttributes as private packageUpdatedEventAttributes;
    }

    private bool $insideAuditTransaction = false;

    /** @var array<string, true>|null Kolom yang ditulis increment() dan sejenisnya, atau null di luar itu. */
    private ?array $incrementedColumns = null;

    /** @var array<string, mixed> Isi baris di database, dibaca tepat sebelum dihapus atau ditambah. */
    private array $rowBefore = [];

    /**
     * Mencatat kejadian dengan nama dari AuditEvent, boleh dengan nilai lama dan baru. Nilainya disaring
     * seperti kolom biasa: hanya nama di `$auditInclude` yang nilainya tercatat, nama di `$auditExclude`
     * tidak tercatat sama sekali, dan daftar (array) disamarkan. Supaya batal bersama perubahan datanya,
     * panggil di dalam transaksi yang sama.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function recordAuditEvent(#[SensitiveParameter] string $event, #[SensitiveParameter] array $old = [], #[SensitiveParameter] array $new = []): void
    {
        $this->writeCustomAudit($event, $old, $new);
    }

    /**
     * Kejadian tambahan saat model dibuat atau diubah, untuk kolom di `$auditExclude` yang perubahannya
     * tetap perlu diketahui. Ditulis dalam transaksi yang sama dengan perubahannya.
     *
     * @param  string  $event  `created`, `updated`, atau `restored`
     * @param  list<string>  $written  kolom yang baru saja ditulis
     * @return list<AuditEvent>
     */
    protected function auditEventsFor(string $event, array $written): array
    {
        return [];
    }

    public function getAuditInclude(): array
    {
        return get_object_vars($this)['auditInclude']
            ?? throw new LogicException(static::class.' harus mengisi $auditInclude dengan kolom yang nilainya boleh dicatat, atau [] bila tidak ada.');
    }

    public function transformAudit(array $data): array
    {
        foreach (['old_values', 'new_values'] as $side) {
            $data[$side] = AuditMask::values($this, $data[$side] ?? []);
        }

        return $data;
    }

    /** Versi paket akan mengisi kolom dengan teks `[BERUBAH]`. */
    public function transitionTo(Audit $audit, bool $old = false): never
    {
        throw new LogicException('Catatan audit tidak memuat nilai lengkap, jadi tidak bisa dipakai untuk memulihkan model.');
    }

    /*
     * Eloquent tidak membungkus perubahan dan event-nya dalam satu transaksi. Semua jalur yang
     * mengubah baris lalu memicu event dibungkus di sini.
     */

    public function save(array $options = [])
    {
        return $this->inAuditTransaction(fn () => parent::save($options));
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  list<string>|string|null  $uniqueBy
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null)
    {
        return $this->inAuditTransaction(fn () => parent::saveOrIgnore($options, $uniqueBy));
    }

    public function delete()
    {
        try {
            return $this->inAuditTransaction(fn () => parent::delete());
        } catch (Throwable $exception) {
            // Milik SoftDeletes. Bila tertinggal dari forceDelete() yang batal, delete() berikutnya menghapus permanen.
            if (isset($this->forceDeleting)) {
                $this->forceDeleting = false;
            }

            throw $exception;
        }
    }

    /** @param  array<string, mixed>  $extra */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        return $this->incrementAudited([$column], $extra, fn () => parent::incrementOrDecrement($column, $amount, $extra, $method));
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        return $this->incrementAudited(array_keys($columns), $extra, fn () => parent::incrementOrDecrementEach($columns, $extra, $method));
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $extra
     * @param  Closure(): mixed  $write
     */
    private function incrementAudited(array $columns, array $extra, Closure $write): mixed
    {
        // Isian `alamat->kota` menulis kolom `alamat`.
        $written = array_map(fn (string $name): string => Str::before($name, '->'), [...$columns, ...array_keys($extra)]);

        return $this->inAuditTransaction(function () use ($extra, $write): mixed {
            $result = $write();

            // Laravel hanya menandai kolom yang ditambah. Tanpa ini, save() berikutnya mencatat isian tambahan sekali lagi.
            if ($this->exists && $result !== false) {
                $this->original = array_replace($this->original, array_intersect_key($this->attributes, $extra));
            }

            return $result;
        }, array_fill_keys($written, true));
    }

    /**
     * @param  mixed  $id
     * @param  array<string, mixed>  $attributes
     * @param  bool  $touch
     * @param  list<string>  $columns
     * @param  Closure|null  $callback
     */
    public function auditAttach(string $relationName, $id, array $attributes = [], $touch = true, $columns = ['*'], $callback = null): void
    {
        $this->inAuditTransaction(function () use ($relationName, $id, $attributes, $touch, $columns, $callback): void {
            $this->packageAuditAttach($relationName, $id, $attributes, $touch, $columns, $callback);
            $this->writeRelationAudit('attach', $relationName);
        });
    }

    /**
     * @param  mixed  $ids
     * @param  bool  $touch
     * @param  list<string>  $columns
     * @param  Closure|null  $callback
     */
    public function auditDetach(string $relationName, $ids = null, $touch = true, $columns = ['*'], $callback = null): int
    {
        return $this->inAuditTransaction(function () use ($relationName, $ids, $touch, $columns, $callback): int {
            $detached = $this->packageAuditDetach($relationName, $ids, $touch, $columns, $callback);

            if ($detached > 0) {
                $this->writeRelationAudit('detach', $relationName);
            }

            return $detached;
        });
    }

    /**
     * @param  mixed  $ids
     * @param  bool  $detaching
     * @param  list<string>  $columns
     * @param  Closure|null  $callback
     * @return array<string, list<int|string>>
     */
    public function auditSync(string $relationName, $ids, $detaching = true, $columns = ['*'], $callback = null): array
    {
        return $this->inAuditTransaction(function () use ($relationName, $ids, $detaching, $columns, $callback): array {
            $changes = $this->packageAuditSync($relationName, $ids, $detaching, $columns, $callback);

            if (array_filter($changes) !== []) {
                $this->writeRelationAudit('sync', $relationName);
            }

            return $changes;
        });
    }

    /**
     * Dikosongkan. Versi paket membawa seluruh atribut model terkait, dan tidak melihat perubahan yang
     * hanya mengenai nilai pivot. Pencatatannya ada di auditAttach(), auditDetach(), dan auditSync().
     */
    private function dispatchRelationAuditEvent(mixed $relationName, mixed $event, mixed $old, mixed $new): void {}

    /** Mematikan observer bawaan paket, karena listener lain bisa menghentikan event sebelum sampai ke sana. */
    public static function bootAuditable(): void {}

    /** Audit ditulis langsung dari sini, sebelum listener mana pun berjalan. */
    protected function fireModelEvent($event, $halt = true)
    {
        // NullDispatcher terpasang selama saveQuietly() dan withoutEvents().
        if (static::getEventDispatcher() instanceof NullDispatcher) {
            return parent::fireModelEvent($event, $halt);
        }

        if (in_array($event, ['created', 'updated', 'deleted'], true)) {
            $this->writeModelAudit($event);
        }

        $result = parent::fireModelEvent($event, $halt);

        // Sesudah semua listener, karena listener juga bisa mengubah barisnya.
        if ($result !== false && ($event === 'deleting' || ($event === 'updating' && $this->incrementedColumns !== null))) {
            $this->rowBefore = $this->storedRow();
        }

        return $result;
    }

    private function writeModelAudit(string $event): void
    {
        if (! $this->insideAuditTransaction) {
            throw new LogicException(static::class.' menimpa save() atau delete() milik AuditsSafely, sehingga audit dan datanya tidak satu transaksi.');
        }

        $deletedAt = $this->softDeleteColumn();

        if ($event === 'updated' && $deletedAt !== null && $this->wasChanged($deletedAt) && $this->getAttribute($deletedAt) === null
            && ($this->incrementedColumns === null || isset($this->incrementedColumns[$deletedAt]))) {
            $event = 'restored';
        }

        // Bisa tertinggal dari pemakaian AuditCustom secara langsung.
        $this->isCustomEvent = false;

        if ($this->setAuditEvent($event)->readyForAuditing()) {
            app(AuditWriter::class)->audit($this);
        }

        if ($event !== 'deleted') {
            $written = $event === 'created' ? $this->attributes : $this->incrementedColumns ?? $this->getDirty();

            foreach ($this->auditEventsFor($event, array_keys($written)) as $extra) {
                $this->writeCustomAudit($extra->value, [], []);
            }
        }
    }

    private function writeRelationAudit(string $event, string $relationName): void
    {
        $this->writeCustomAudit($event, [$relationName => AuditMask::MASK], [$relationName => AuditMask::MASK]);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function writeCustomAudit(#[SensitiveParameter] string $event, #[SensitiveParameter] array $old, #[SensitiveParameter] array $new): void
    {
        if (static::isAuditingDisabled()) {
            return;
        }

        $this->auditEvent = $event;
        $this->isCustomEvent = true;
        [$this->auditCustomOld, $this->auditCustomNew] = [$old, $new];

        try {
            app(AuditWriter::class)->audit($this);
        } finally {
            $this->isCustomEvent = false;
            $this->auditCustomOld = $this->auditCustomNew = null;
        }
    }

    /**
     * Tanpa penyaring daftar izin, karena kolom di luar daftar tetap tercatat sebagai `[BERUBAH]`.
     */
    protected function isAttributeAuditable(string $attribute): bool
    {
        return ! in_array($attribute, $this->excludedAttributes, true);
    }

    protected function resolveAuditExclusions(): void
    {
        $this->excludedAttributes = [
            ...$this->getAuditExclude(),
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
            $this->softDeleteColumn(),
        ];
    }

    /** Sama dengan SoftDeletes::getDeletedAtColumn(), yang tidak ada di model tanpa SoftDeletes. */
    private function softDeleteColumn(): ?string
    {
        $constant = static::class.'::DELETED_AT';

        return static::isSoftDeletable() ? (defined($constant) ? constant($constant) : 'deleted_at') : null;
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getCreatedEventAttributes(): array
    {
        return [[], $this->auditSnapshot()];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getCustomEventAttributes(): array
    {
        return [$this->auditableColumns($this->auditCustomOld ?? []), $this->auditableColumns($this->auditCustomNew ?? [])];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getUpdatedEventAttributes(): array
    {
        if ($this->incrementedColumns === null) {
            return $this->packageUpdatedEventAttributes();
        }

        return [
            $this->auditableColumns(array_intersect_key($this->rowBefore, $this->incrementedColumns)),
            $this->auditableColumns(array_intersect_key($this->storedRow(), $this->incrementedColumns)),
        ];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getDeletedEventAttributes(): array
    {
        return [$this->auditableColumns(array_diff_key($this->rowBefore, [$this->getKeyName() => true])), []];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getRestoredEventAttributes(): array
    {
        return $this->getUpdatedEventAttributes();
    }

    /**
     * Atribut yang ada, ditambah kolom tabel yang tidak diisi. Tanpa tambahan itu, kolom sensitif yang
     * dibiarkan kosong saat model dibuat akan ketahuan karena namanya tidak tercatat.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshot(): array
    {
        $columns = $this->getConnection()->getSchemaBuilder()->getColumnListing($this->getTable());
        $masked = array_diff($columns, AuditMask::allowedColumns($this), [$this->getKeyName()]);
        $attributes = array_diff_key($this->attributes, [$this->getKeyName() => true]);

        return $this->auditableColumns($attributes + array_fill_keys($masked, null));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function auditableColumns(#[SensitiveParameter] array $values): array
    {
        return array_filter($values, $this->isAttributeAuditable(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Isi baris ini di database, atau kosong bila sudah tidak ada. Nilai di memori bisa usang, belum
     * dimuat, atau belum disimpan. Barisnya dikunci sampai transaksi selesai, supaya proses lain tidak
     * mengubahnya di antaranya. Kuncinya sama dengan milik UPDATE, jadi tidak menahan foreign key.
     *
     * @return array<string, mixed>
     */
    private function storedRow(): array
    {
        return (array) $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->lock('for no key update')->first();
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @param  array<string, true>|null  $incrementedColumns
     * @return TResult
     */
    private function inAuditTransaction(Closure $write, ?array $incrementedColumns = null): mixed
    {
        $before = [$this->attributes, $this->original, $this->changes, $this->previous, $this->exists, $this->wasRecentlyCreated];
        // Listener bisa menyimpan model yang sama di tengah jalan, jadi keadaan luarnya dikembalikan sesudahnya.
        $outer = [$this->insideAuditTransaction, $this->incrementedColumns, $this->rowBefore];
        [$this->insideAuditTransaction, $this->incrementedColumns, $this->rowBefore] = [true, $incrementedColumns, []];

        try {
            return $this->getConnection()->transaction(fn () => $write());
        } catch (Throwable $exception) {
            // Tanpa ini, model yang batal dibuat tetap mengaku tersimpan, dan save() berikutnya tidak menulis apa pun.
            [$this->attributes, $this->original, $this->changes, $this->previous, $this->exists, $this->wasRecentlyCreated] = $before;

            throw $exception;
        } finally {
            [$this->insideAuditTransaction, $this->incrementedColumns, $this->rowBefore] = $outer;
        }
    }
}
