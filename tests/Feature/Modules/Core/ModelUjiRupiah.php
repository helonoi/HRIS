<?php

namespace Tests\Feature\Modules\Core;

use App\Modules\Core\Casts\RupiahCast;
use Illuminate\Database\Eloquent\Model;

/** Model untuk menguji RupiahCast. Tabelnya sementara dan dibuat di RupiahCastTest. */
class ModelUjiRupiah extends Model
{
    protected $table = 'uji_rupiah';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['nominal' => RupiahCast::class];
    }
}
