<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;
use Tests\Fixtures\ModulFiktif\Contoh\Events\ContohTerjadi;
use Tests\Fixtures\ModulFiktif\Contoh\Listeners\CatatContoh;
use Tests\Fixtures\ModulFiktif\Penerima\Listeners\Laporan\CatatContohModulLain;
use Tests\TestCase;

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

it('menjalankan listener modul sendiri dan modul lain, masing-masing tepat satu kali', function () {
    event($event = new ContohTerjadi);

    expect($event->diterima)->toEqualCanonicalizing([CatatContoh::class, CatatContohModulLain::class]);
});

it('mengembalikan daftar jalur event setelah tes selesai', function () {
    $daftar = fn (): mixed => (new ReflectionProperty(EventServiceProvider::class, 'eventDiscoveryPaths'))->getValue();
    // Satu putaran tes lengkap di dalam tes ini, supaya tidak bergantung pada urutan tes.
    $tesLain = new class('tes lain') extends TestCase
    {
        use MemakaiModulFiktif;
    };
    $semula = $daftar();

    (fn () => $this->setUp())->call($tesLain);
    $selamaTes = $daftar();
    (fn () => $this->tearDown())->call($tesLain);
    Container::setInstance($this->app);
    Facade::setFacadeApplication($this->app);

    expect($selamaTes)->not->toBe($semula)
        ->and($daftar())->toBe($semula);
});
