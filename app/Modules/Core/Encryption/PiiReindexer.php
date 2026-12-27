<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use App\Modules\Core\Casts\EncryptedColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menghitung ulang semua blind index dengan PII_INDEX_KEY yang sekarang. Internal modul Core.
 *
 * Semua tabel dalam satu transaksi: dua kunci index sekaligus membuat aturan unik tidak berlaku dan sebagian
 * data tidak ditemukan. Bila satu baris saja gagal, tidak ada index yang berubah.
 */
final readonly class PiiReindexer
{
    private const int CHUNK_ROWS = 500;

    public function __construct(private EncryptedModels $models, private PiiCipher $cipher) {}

    public function reindexAll(): PiiColumnReport
    {
        $models = $this->models->all();
        $report = new PiiColumnReport($models, ['dihitung ulang', 'sudah cocok', 'tidak terbuka', 'salah format', 'ditolak database', 'bernomor sama']);
        DB::beginTransaction();

        try {
            // Mode pemeliharaan tidak menghentikan job yang sedang berjalan. Penulisan lain ditahan di semua tabel
            // sekaligus sampai transaksinya selesai, sedangkan pembacaan tetap boleh.
            foreach ($models as [$model]) {
                DB::statement('lock table '.DB::getQueryGrammar()->wrapTable($model->getTable()).' in share row exclusive mode');
            }

            foreach ($models as [$model, $columns]) {
                $this->reindex($model, $columns, $report);
            }

            $report->failures === [] ? DB::commit() : DB::rollBack();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return $report;
    }

    /** @param  list<string>  $columns */
    private function reindex(Model $model, array $columns, PiiColumnReport $report): void
    {
        [$table, $key] = [$model->getTable(), $model->getKeyName()];
        $postponed = [];

        // Bukan query milik model, supaya baris yang terhapus lunak atau tersaring global scope ikut diproses.
        foreach (DB::table($table)->select([$key, ...$columns, ...array_map(EncryptedColumn::indexColumn(...), $columns)])->lazyById(self::CHUNK_ROWS, $key) as $row) {
            $changes = [];

            foreach ($columns as $column) {
                $current = $row->{EncryptedColumn::indexColumn($column)};

                if ($row->{$column} === null && $current === null) {
                    continue;
                }

                try {
                    $value = $row->{$column} === null ? null : $this->cipher->decrypt($row->{$column});
                } catch (PiiDecryptionFailed) {
                    $report->fail($table, $column, 'tidak terbuka', $row->{$key});

                    continue;
                }

                $index = EncryptedColumn::searchIndex($model, $column, $value);

                if ($index === null && $value !== null) {
                    $report->fail($table, $column, 'salah format', $row->{$key});
                } elseif ($index === $current) {
                    $report->add($table, $column, 'sudah cocok');
                } else {
                    $changes[$column] = $index;
                }
            }

            try {
                $this->write($table, $key, $row->{$key}, $changes, $report);
            } catch (UniqueConstraintViolationException) {
                // Index barunya masih dipegang baris lain, yang bisa saja baru melepasnya sesudah ini. Baris ini dicoba
                // lagi di akhir, dan sementara itu memakai index acak supaya index lamanya bisa dipakai baris lain.
                DB::table($table)->where($key, $row->{$key})->update($this->indexes(array_map(fn (): string => bin2hex(random_bytes(32)), array_filter($changes))));
                $postponed[$row->{$key}] = $changes;
            }
        }

        foreach ($postponed as $id => $changes) {
            try {
                $this->write($table, $key, $id, $changes, $report);
            } catch (UniqueConstraintViolationException $exception) {
                $column = array_find(array_keys($changes), fn (string $column): bool => in_array(EncryptedColumn::indexColumn($column), $exception->columns, true)) ?? throw $exception;
                $report->fail($table, $column, 'bernomor sama', DB::table($table)->where($this->indexes([$column => $changes[$column]]))->value($key));
                $report->fail($table, $column, 'bernomor sama', $id);
            }
        }
    }

    /**
     * @param  array<string, ?string>  $changes  Index baru per kolom terenkripsi.
     *
     * @throws UniqueConstraintViolationException
     */
    private function write(string $table, string $key, int|string $id, array $changes, PiiColumnReport $report): void
    {
        if ($changes === []) {
            return;
        }

        try {
            // Savepoint, supaya baris berikutnya tetap bisa diperiksa setelah satu baris ditolak. Trigger juga bisa
            // membatalkan perubahan tanpa galat, sehingga tidak ada baris yang berubah.
            $written = DB::transaction(fn (): int => DB::table($table)->where($key, $id)->update($this->indexes($changes))) === 1;
        } catch (QueryException $exception) {
            $written = $exception instanceof UniqueConstraintViolationException ? throw $exception : false;
        }

        foreach (array_keys($changes) as $column) {
            $written ? $report->add($table, $column, 'dihitung ulang') : $report->fail($table, $column, 'ditolak database', $id);
        }
    }

    /**
     * @param  array<string, ?string>  $changes
     * @return array<string, ?string> Isi yang sama, dengan nama kolom index-nya.
     */
    private function indexes(array $changes): array
    {
        return array_combine(array_map(EncryptedColumn::indexColumn(...), array_keys($changes)), $changes);
    }
}
