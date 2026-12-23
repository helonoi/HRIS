<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Closure;
use Exception;
use Generator;
use Illuminate\Database\PostgresConnection;
use PDOException;
use Throwable;

/**
 * Koneksi PostgreSQL yang membersihkan galat sebelum keluar. Exception handler saja tidak cukup, karena
 * `failed_jobs` tidak melewatinya. Setiap method di sini adalah satu jalan keluar PDOException. Pemakaian
 * getPdo() secara langsung tidak terlindungi, kecuali di dalam DB::transaction().
 */
final class CleanPostgresConnection extends PostgresConnection
{
    /** @param  array<mixed>  $bindings */
    protected function runQueryCallback($query, $bindings, Closure $callback): mixed
    {
        // Dibersihkan sebelum Laravel menyalin teksnya ke QueryException.
        return parent::runQueryCallback($query, $bindings, fn (...$arguments) => $this->cleaned(fn () => $callback(...$arguments)));
    }

    protected function parseUniqueConstraintViolation(Exception $exception): array
    {
        return ['columns' => $exception instanceof CleanedPdoException ? $exception->columns : []]
            + parent::parseUniqueConstraintViolation($exception);
    }

    /**
     * Barisnya bisa baru diambil setelah runQueryCallback() selesai, yaitu bila PDO::ATTR_PREFETCH dimatikan.
     *
     * @param  array<mixed>  $bindings
     * @param  array<mixed>  $fetchUsing
     */
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
    {
        try {
            yield from parent::cursor($query, $bindings, $useReadPdo, $fetchUsing);
        } catch (PDOException $e) {
            throw (new PostgresErrorCleaner)->clean($e);
        }
    }

    /** Juga membuat savepoint. */
    protected function createTransaction(): void
    {
        $this->cleaned(fn () => parent::createTransaction());
    }

    /** Constraint `deferrable` baru diperiksa di sini. */
    public function commit(): void
    {
        $this->cleaned(fn () => parent::commit());
    }

    public function rollBack($toLevel = null): void
    {
        $this->cleaned(fn () => parent::rollBack($toLevel));
    }

    protected function handleTransactionException(Throwable $e, $currentAttempt, $maxAttempts): void
    {
        parent::handleTransactionException((new PostgresErrorCleaner)->clean($e), $currentAttempt, $maxAttempts);
    }

    /** DB::transaction() memanggil PDO::commit() sendiri, bukan lewat commit(). */
    protected function handleCommitTransactionException(Throwable $e, $currentAttempt, $maxAttempts): void
    {
        $this->cleaned(fn () => parent::handleCommitTransactionException((new PostgresErrorCleaner)->clean($e), $currentAttempt, $maxAttempts));
    }

    private function cleaned(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (PDOException $e) {
            throw (new PostgresErrorCleaner)->clean($e);
        }
    }
}
