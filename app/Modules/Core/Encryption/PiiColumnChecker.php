<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use App\Modules\Core\Casts\EncryptedColumn;
use Illuminate\Support\Facades\DB;

/** Membuka setiap nilai terenkripsi dan menghitung ulang index-nya, tanpa menulis apa pun. Internal modul Core. */
final readonly class PiiColumnChecker
{
    private const int CHUNK_ROWS = 500;

    public function __construct(private EncryptedModels $models, private PiiCipher $cipher) {}

    public function checkAll(): PiiColumnReport
    {
        $models = $this->models->all();
        $report = new PiiColumnReport($models, ['cocok', 'tidak terbuka', 'salah format', 'index tidak cocok', 'masih memakai kunci lama']);

        foreach ($models as [$model, $columns]) {
            [$table, $key] = [$model->getTable(), $model->getKeyName()];

            // Bukan query milik model, supaya baris yang terhapus lunak atau tersaring global scope ikut diperiksa.
            foreach (DB::table($table)->select([$key, ...$columns, ...array_map(EncryptedColumn::indexColumn(...), $columns)])->lazyById(self::CHUNK_ROWS, $key) as $row) {
                foreach ($columns as $column) {
                    [$stored, $index] = [$row->{$column}, $row->{EncryptedColumn::indexColumn($column)}];

                    if ($stored === null) {
                        if ($index !== null) {
                            $report->fail($table, $column, 'index tidak cocok', $row->{$key});
                        }

                        continue;
                    }

                    try {
                        // Index yang dipakai whereEncrypted() untuk mencari nilai ini. Null bila nilainya melanggar aturan jenisnya.
                        $expected = EncryptedColumn::searchIndex($model, $column, $this->cipher->decrypt($stored));
                    } catch (PiiDecryptionFailed) {
                        $report->fail($table, $column, 'tidak terbuka', $row->{$key});

                        continue;
                    }

                    if (! $this->cipher->usesCurrentKey($stored)) {
                        $report->add($table, $column, 'masih memakai kunci lama');
                    }

                    match ($expected) {
                        null => $report->fail($table, $column, 'salah format', $row->{$key}),
                        $index => $report->add($table, $column, 'cocok'),
                        default => $report->fail($table, $column, 'index tidak cocok', $row->{$key}),
                    };
                }
            }
        }

        return $report;
    }
}
