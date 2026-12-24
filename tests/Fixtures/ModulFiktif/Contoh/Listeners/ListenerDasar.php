<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Listeners;

use Tests\Fixtures\ModulFiktif\Contoh\Events\ContohTerjadi;

abstract class ListenerDasar
{
    protected function catat(ContohTerjadi $event): void
    {
        $event->diterima[] = static::class;
    }
}
