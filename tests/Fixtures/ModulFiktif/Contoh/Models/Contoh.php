<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Models;

use Illuminate\Database\Eloquent\Model;

/** Tabelnya dibuat di tes yang membutuhkannya. */
final class Contoh extends Model
{
    protected $table = 'uji_modul_contoh';

    protected $guarded = [];

    public $timestamps = false;
}
