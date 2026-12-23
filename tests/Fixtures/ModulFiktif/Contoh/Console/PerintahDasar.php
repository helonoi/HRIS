<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Console;

use Illuminate\Console\Command;

abstract class PerintahDasar extends Command
{
    public function handle(): void
    {
        $this->line('Perintah modul fiktif berjalan.');
    }
}
