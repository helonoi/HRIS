<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;

uses(MemakaiModulFiktif::class);

it('menjalankan perintah modul fiktif', function () {
    expect(Artisan::call('modul-fiktif:contoh'))->toBe(0)
        ->and(Artisan::output())->toContain('Perintah modul fiktif berjalan.');
});

it('memuat jadwal modul fiktif tepat satu kali', function () {
    $jadwal = array_map(fn (Event $event): string => "{$event->expression} {$event->command}", app(Schedule::class)->events());

    expect($jadwal)->toHaveCount(1)
        ->and($jadwal[0])->toStartWith('0 3 * * * ')->toEndWith(' modul-fiktif:contoh');
});

it('hanya mendaftarkan perintah Core lewat penemuan modul', function () {
    // app/Modules/ tidak dibaca di tes ini, jadi pendaftaran manual yang tersisa akan ketahuan.
    expect(Artisan::all())->toHaveKey('inspire')->not->toHaveKey('regulasi:impor');
});
