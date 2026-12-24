<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Listeners;

use Tests\Fixtures\ModulFiktif\Contoh\Events\ContohTerjadi;

final class CatatContoh extends ListenerDasar
{
    public function handle(ContohTerjadi $event): void
    {
        $this->catat($event);
    }
}
