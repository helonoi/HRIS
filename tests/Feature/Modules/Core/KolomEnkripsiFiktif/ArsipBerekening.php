<?php

namespace Tests\Feature\Modules\Core\KolomEnkripsiFiktif;

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\SensitiveValue;

/** Model kedua di tabel yang sama, dengan satu kolom tambahan. */
final class ArsipBerekening extends Arsip
{
    protected function casts(): array
    {
        return [...parent::casts(), 'rekening' => EncryptedColumn::of(SensitiveValue::BankAccount)];
    }
}
