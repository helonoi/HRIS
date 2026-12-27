<?php

namespace Tests\Feature\Modules\Core\KolomEnkripsiFiktif;

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Arsip extends ModelDasar
{
    use HasEncryptedColumns, SoftDeletes;

    protected $table = 'uji_kunci_arsip';

    protected $hidden = ['nik', 'rekening'];

    protected static function booted(): void
    {
        static::addGlobalScope('terbuka', fn (Builder $query) => $query->where('rahasia', false));
    }

    protected function casts(): array
    {
        return ['nik' => EncryptedColumn::of(SensitiveValue::Nik)];
    }
}
