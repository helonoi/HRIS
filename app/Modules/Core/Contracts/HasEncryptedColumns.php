<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Casts\BlindIndexColumn;
use App\Modules\Core\Casts\EncryptedColumn;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Untuk model dengan kolom terenkripsi. Di model, masukkan `nik` ke $hidden dan beri cast
 * `EncryptedColumn::of(SensitiveValue::Nik)`. Kolom `nik_index` terisi, tersembunyi, dan terjaga
 * sendiri. Kedua kolomnya bertipe `text`.
 *
 * Perubahan lewat query builder tidak melewati cast, jadi tabelnya juga perlu CHECK yang menolak nilai
 * polos dan pasangan yang tidak lengkap.
 *
 * @phpstan-require-extends Model
 */
// @phpstan-ignore trait.unused
trait HasEncryptedColumns
{
    /** Berjalan sebelum Laravel menggabungkan casts() ke $casts, jadi keduanya dibaca di sini. */
    protected function initializeHasEncryptedColumns(): void
    {
        foreach (EncryptedColumn::columnsIn([...$this->casts, ...$this->casts()]) as $column) {
            $index = EncryptedColumn::indexColumn($column);
            $this->mergeCasts([$index => BlindIndexColumn::class]);
            $this->mergeHidden([$index]);
        }
    }

    /*
     * Dua method ini dilewati setiap penyimpanan, juga saveQuietly() dan withoutEvents() yang tidak
     * memicu event.
     */

    /** @return array<string, mixed> */
    protected function getAttributesForInsert()
    {
        $this->requireHiddenColumns();

        return parent::getAttributesForInsert();
    }

    protected function getDirtyForUpdate()
    {
        $this->requireHiddenColumns();

        return parent::getDirtyForUpdate();
    }

    private function requireHiddenColumns(): void
    {
        // Diperiksa di instance baru, karena makeVisible() dan makeHidden() mengubah instance ini saja.
        $exposed = array_diff(EncryptedColumn::columnsIn($this->getCasts()), $this->newInstance()->getHidden());

        if ($exposed !== []) {
            throw new LogicException(static::class.' harus memasukkan kolom '.implode(', ', $exposed).' ke $hidden.');
        }
    }
}
