<?php

use App\Modules\Core\Console\PurgeFilesCommand;
use Illuminate\Support\Facades\Schedule;

// Kuncinya kedaluwarsa sebelum putaran berikutnya. Bawaannya 24 jam, sehingga proses yang mati mendadak
// menahan pembersihan selama itu. Putaran yang tetap tumpang tindih tidak berbahaya.
Schedule::command(PurgeFilesCommand::class)->hourly()->withoutOverlapping(55);
