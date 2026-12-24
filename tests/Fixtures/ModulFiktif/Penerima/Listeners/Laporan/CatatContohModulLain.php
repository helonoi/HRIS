<?php

namespace Tests\Fixtures\ModulFiktif\Penerima\Listeners\Laporan;

use Tests\Fixtures\ModulFiktif\Contoh\Events\ContohTerjadi;

final class CatatContohModulLain
{
    public function __invoke(ContohTerjadi $event): void
    {
        $event->diterima[] = self::class;
    }
}
