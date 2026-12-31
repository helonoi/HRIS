<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Modules\Core\ModelUjiAudit;

// Laravel mematikan event perintah artisan selama tes. Di server event itu selalu menyala.
uses(WithConsoleEvents::class);

// Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
const NIK_UJI_KONTEKS = '9971030303030003';

class JobUjiKonteks implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $isi) {}

    public function handle(): void
    {
        catatUjiKonteks();
    }
}

function catatUjiKonteks(): void
{
    (new ModelUjiAudit)->setRawAttributes(['id' => 7], true)->recordAuditEvent('diperiksa');
}

/** @return list<string|null> */
function konteksTercatat(): array
{
    expect((string) DB::scalar("select string_agg(audits::text, ' ') from audits"))->not->toContain(NIK_UJI_KONTEKS);

    return DB::table('audits')->orderBy('id')->pluck('context')->all();
}

it('mencatat pola route tanpa isi alamat, query string, maupun header', function (string $metode) {
    Route::match(['get', 'post'], 'uji/{record}/ubah/{lain?}', fn () => catatUjiKonteks());
    $nik = NIK_UJI_KONTEKS;

    $this->call($metode, "/uji/{$nik}/ubah?nik={$nik}", ['nik' => $nik], server: [
        'HTTP_REFERER' => "http://localhost/{$nik}", 'HTTP_X_LIVEWIRE' => $nik, 'HTTP_X_ORIGINAL_URL' => "/{$nik}",
        'HTTP_X_FORWARDED_PREFIX' => "/{$nik}", 'HTTP_USER_AGENT' => $nik,
    ])->assertOk();

    expect(konteksTercatat())->toBe(['uji/{record}/ubah/{lain?}']);
})->with(['GET', 'POST']);

it('mencatat nama perintah artisan tanpa argumen dan opsinya', function () {
    Artisan::command('uji:dalam {nik}', fn () => catatUjiKonteks());
    Artisan::command('uji:gagal {nik}', fn () => throw new RuntimeException('gagal'));
    Artisan::command('uji:luar {nik} {--nik=}', function (string $nik): void {
        catatUjiKonteks();
        Artisan::call('uji:dalam', ['nik' => $nik]);
        rescue(fn () => Artisan::call('uji:gagal', ['nik' => $nik]), report: false);
        catatUjiKonteks();
    });

    Artisan::call('uji:luar '.NIK_UJI_KONTEKS.' --nik='.NIK_UJI_KONTEKS);
    // Di luar permintaan HTTP dan perintah.
    catatUjiKonteks();

    expect(konteksTercatat())->toBe(['uji:luar', 'uji:dalam', 'uji:luar', null]);
});

it('mencatat nama perintah worker untuk job antrean', function () {
    dispatch(new JobUjiKonteks(NIK_UJI_KONTEKS))->onConnection('database');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

    expect(konteksTercatat())->toBe(['queue:work']);
});
