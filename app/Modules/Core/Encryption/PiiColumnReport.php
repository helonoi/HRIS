<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Illuminate\Database\Eloquent\Model;

/** Hasil perintah per kolom. Hanya memuat nama tabel dan kolom, id, dan jumlah, jadi aman dicetak. Internal modul Core. */
final class PiiColumnReport
{
    /** @var array<string, array<string, int>> Jumlah tiap hasil, per `tabel.kolom`. */
    public private(set) array $counts = [];

    /** @var array<string, list<int|string>> Id baris yang gagal, per alasan dan kolom. */
    public private(set) array $failures = [];

    /**
     * @param  list<array{Model, list<string>}>  $models
     * @param  list<string>  $outcomes  Semua hasil yang mungkin, supaya yang jumlahnya 0 ikut tercetak.
     */
    public function __construct(array $models, array $outcomes)
    {
        foreach ($models as [$model, $columns]) {
            foreach ($columns as $column) {
                $this->counts["{$model->getTable()}.{$column}"] = array_fill_keys($outcomes, 0);
            }
        }
    }

    public function add(string $table, string $column, string $outcome): void
    {
        $this->counts["{$table}.{$column}"][$outcome]++;
    }

    public function fail(string $table, string $column, string $reason, int|string $id): void
    {
        $this->add($table, $column, $reason);
        $this->failures["{$reason} di {$table}.{$column}"][] = $id;
    }

    public function total(string $outcome): int
    {
        return array_sum(array_column($this->counts, $outcome));
    }
}
