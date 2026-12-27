<?php

namespace Tests\Feature\Modules\Core\KolomEnkripsiFiktif\Laporan;

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\ModelDasar;

/** Tabel kedua, dengan kunci utama berupa teks yang tidak bernama id. */
final class Setoran extends ModelDasar
{
    use HasEncryptedColumns;

    protected $table = 'uji_kunci_setoran';

    protected $primaryKey = 'kode';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $hidden = ['rekening'];

    protected function casts(): array
    {
        return ['rekening' => EncryptedColumn::of(SensitiveValue::BankAccount)];
    }
}
