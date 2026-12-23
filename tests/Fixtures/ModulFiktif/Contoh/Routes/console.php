<?php

use Illuminate\Support\Facades\Schedule;
use Tests\Fixtures\ModulFiktif\Contoh\Console\Laporan\PerintahContoh;

Schedule::command(PerintahContoh::class)->dailyAt('03:00');
