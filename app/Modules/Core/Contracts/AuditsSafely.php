<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Services\AuditMask;
use App\Modules\Core\Services\AuditWriter;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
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
// @phpstan-ignore trait.unused
trait AuditsSafely
{
    use Auditable {
        auditAttach as private packageAuditAttach;
        auditDetach as private packageAuditDetach;
        auditSync as private packageAuditSync;
    }

    private bool $insideAuditTransaction = false;

    /**
     * Mencatat kejadian tanpa nilai apa pun, misalnya `password_diganti`. Teks yang ditolak bisa saja
     * berisi NIK, jadi disembunyikan dari stack trace.
     */
    public function recordAuditEvent(#[SensitiveParameter] string $event): void
    {
        $this->writeCustomAudit($event, []);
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
        return $this->inAuditTransaction(fn () => parent::delete());
    }

    /** @param  array<string, mixed>  $extra */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        return $this->inAuditTransaction(fn () => parent::incrementOrDecrement($column, $amount, $extra, $method));
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        return $this->inAuditTransaction(fn () => parent::incrementOrDecrementEach($columns, $extra, $method));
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
            $this->writeCustomAudit('attach', [$relationName => AuditMask::MASK]);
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
                $this->writeCustomAudit('detach', [$relationName => AuditMask::MASK]);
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
                $this->writeCustomAudit('sync', [$relationName => AuditMask::MASK]);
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
        if (in_array($event, ['created', 'updated', 'deleted'], true) && ! static::getEventDispatcher() instanceof NullDispatcher) {
            $this->writeModelAudit($event);
        }

        return parent::fireModelEvent($event, $halt);
    }

    private function writeModelAudit(string $event): void
    {
        if (! $this->insideAuditTransaction) {
            throw new LogicException(static::class.' menimpa save() atau delete() milik AuditsSafely, sehingga audit dan datanya tidak satu transaksi.');
        }

        $deletedAt = $this->softDeleteColumn();

        if ($event === 'updated' && $deletedAt !== null && $this->wasChanged($deletedAt) && $this->getAttribute($deletedAt) === null) {
            $event = 'restored';
        }

        // Bisa tertinggal dari pemakaian AuditCustom secara langsung.
        $this->isCustomEvent = false;

        if ($this->setAuditEvent($event)->readyForAuditing()) {
            app(AuditWriter::class)->audit($this);
        }
    }

    /** @param  array<string, string>  $values */
    private function writeCustomAudit(#[SensitiveParameter] string $event, array $values): void
    {
        if (static::isAuditingDisabled()) {
            return;
        }

        $this->auditEvent = $event;
        $this->isCustomEvent = true;
        $this->auditCustomOld = $this->auditCustomNew = $values;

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
        return [[], $this->auditSnapshot($this->attributes)];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    protected function getDeletedEventAttributes(): array
    {
        // Nilai di database, bukan perubahan di memori yang belum disimpan.
        return [$this->auditSnapshot($this->getRawOriginal()), []];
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
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function auditSnapshot(#[SensitiveParameter] array $attributes): array
    {
        $columns = $this->getConnection()->getSchemaBuilder()->getColumnListing($this->getTable());
        $masked = array_diff($columns, AuditMask::allowedColumns($this), [$this->getKeyName()]);
        $attributes = array_diff_key($attributes, [$this->getKeyName() => true]);

        return array_filter($attributes + array_fill_keys($masked, null), $this->isAttributeAuditable(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    private function inAuditTransaction(Closure $write): mixed
    {
        $before = [$this->attributes, $this->original, $this->changes, $this->previous, $this->exists, $this->wasRecentlyCreated];
        $outer = $this->insideAuditTransaction;
        $this->insideAuditTransaction = true;

        try {
            return $this->getConnection()->transaction(fn () => $write());
        } catch (Throwable $exception) {
            // Tanpa ini, model yang batal dibuat tetap mengaku tersimpan, dan save() berikutnya tidak menulis apa pun.
            [$this->attributes, $this->original, $this->changes, $this->previous, $this->exists, $this->wasRecentlyCreated] = $before;

            // Milik SoftDeletes. Bila tertinggal dari forceDelete() yang gagal, delete() berikutnya menghapus permanen.
            if (isset($this->forceDeleting)) {
                $this->forceDeleting = false;
            }

            throw $exception;
        } finally {
            $this->insideAuditTransaction = $outer;
        }
    }
}
