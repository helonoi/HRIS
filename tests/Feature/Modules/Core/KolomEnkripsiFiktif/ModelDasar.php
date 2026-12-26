<?php

namespace Tests\Feature\Modules\Core\KolomEnkripsiFiktif;

use Illuminate\Database\Eloquent\Model;

abstract class ModelDasar extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}
