<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * Tes ini menjalankan `artisan` dan `public/index.php` sungguhan di salinan aplikasi, supaya modul yang
 * salah dan file cache tidak pernah ada di repo, juga bila tesnya berhenti di tengah jalan.
 */

function jalankanSalinanModul(string $folder, array $argumen, array $env = []): ProcessResult
{
    // Lebar terminal dibesarkan supaya jalur file di pesan galat tidak terpotong baris.
    return Process::path($folder)->env(['COLUMNS' => '500', ...$env])->run([PHP_BINARY, ...$argumen]);
}

beforeEach(function () {
    $this->salinan = (string) realpath(sys_get_temp_dir()).'/salinan-modul-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->salinan, 0700);
    foreach (['bootstrap/cache', 'public', 'storage/logs', 'storage/framework/views', 'vendor', 'app/Modules/Cuti/Console', 'app/Modules/Cuti/Routes'] as $folder) {
        File::makeDirectory("{$this->salinan}/{$folder}", recursive: true);
    }
    foreach (['artisan', 'composer.json', 'public/index.php', 'bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
        File::copy(base_path($file), "{$this->salinan}/{$file}");
    }
    foreach (['config', 'resources', 'routes', 'vendor/composer'] as $folder) {
        symlink(base_path($folder), "{$this->salinan}/{$folder}");
    }
    File::copyDirectory(app_path('Modules/Core'), "{$this->salinan}/app/Modules/Core");
    // Autoload yang sama dengan aplikasi, ditambah isi app/ milik salinan.
    File::put("{$this->salinan}/vendor/autoload.php", sprintf(
        "<?php \$loader = require %s; \$loader->addPsr4('App\\\\', %s);",
        var_export(base_path('vendor/autoload.php'), true),
        var_export("{$this->salinan}/app", true),
    ));

    $this->tulisPerintah = fn (string $class) => File::put(
        "{$this->salinan}/app/Modules/Cuti/Console/HitungCuti.php",
        "<?php namespace App\Modules\Cuti\Console; class {$class} extends \Illuminate\Console\Command { protected \$signature = 'cuti:hitung'; }",
    );
});

afterEach(fn () => File::deleteDirectory($this->salinan));

it('menggagalkan semua perintah artisan bila satu modul salah, tetapi tidak memindai modul di permintaan web', function () {
    ($this->tulisPerintah)('Hitungcuti');

    // env:decrypt tidak menyalakan provider, jadi jalurnya berbeda dari perintah lain.
    foreach (['package:discover', 'list', 'env:decrypt'] as $perintah) {
        $hasil = jalankanSalinanModul($this->salinan, ['artisan', $perintah]);

        expect($hasil->exitCode())->toBe(1)
            ->and($hasil->output().$hasil->errorOutput())->toContain(
                "{$this->salinan}/app/Modules/Cuti/Console/HitungCuti.php harus berisi class App\Modules\Cuti\Console\HitungCuti",
                'isinya App\Modules\Cuti\Console\Hitungcuti',
            );
    }

    // Tanpa app/Modules/, pemindaian perintah dan jadwal menjadi galat, juga yang tidak memeriksa class.
    File::deleteDirectory("{$this->salinan}/app/Modules");
    $web = jalankanSalinanModul($this->salinan, ['public/index.php'], [
        'APP_RUNNING_IN_CONSOLE' => 'false', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/up', 'HTTP_HOST' => 'localhost',
    ]);

    expect($web->output())->toContain('Application up')
        ->and($web->exitCode())->toBe(0);
});

it('mendaftarkan perintah dan jadwal tepat satu kali, sebelum dan sesudah optimize', function () {
    ($this->tulisPerintah)('HitungCuti');
    File::put(
        "{$this->salinan}/app/Modules/Cuti/Routes/console.php",
        "<?php Illuminate\Support\Facades\Schedule::command('cuti:hitung')->daily();",
    );
    $periksa = function (): void {
        $daftar = jalankanSalinanModul($this->salinan, ['artisan', 'list', '--raw'])->output();
        $jadwal = jalankanSalinanModul($this->salinan, ['artisan', 'schedule:list'])->output();

        expect(preg_match_all('/^regulasi:impor\s/m', $daftar))->toBe(1)
            ->and(preg_match_all('/^cuti:hitung\b/m', $daftar))->toBe(1)
            ->and(substr_count($jadwal, 'cuti:hitung'))->toBe(1);
    };

    $periksa();
    expect(jalankanSalinanModul($this->salinan, ['artisan', 'optimize'])->exitCode())->toBe(0)
        ->and("{$this->salinan}/bootstrap/cache/config.php")->toBeFile()
        ->and("{$this->salinan}/bootstrap/cache/routes-v7.php")->toBeFile()
        ->and("{$this->salinan}/bootstrap/cache/events.php")->toBeFile();
    $periksa();
});

it('menjalankan listener tepat satu kali di permintaan web, dan tidak memindai modul setelah event:cache', function () {
    foreach (['Listeners', 'Modules/Cuti/Listeners'] as $folder) {
        File::ensureDirectoryExists("{$this->salinan}/app/{$folder}");
        File::put("{$this->salinan}/app/{$folder}/CatatPermintaan.php", '<?php namespace App\\'.strtr($folder, '/', '\\').';
            class CatatPermintaan
            {
                public function handle(\Illuminate\Foundation\Http\Events\RequestHandled $event): void
                {
                    file_put_contents(storage_path("listener.txt"), self::class."\n", FILE_APPEND);
                }
            }');
    }
    $catatan = "{$this->salinan}/storage/listener.txt";
    $web = fn (): ProcessResult => jalankanSalinanModul($this->salinan, ['public/index.php'], [
        'APP_RUNNING_IN_CONSOLE' => 'false', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/up', 'HTTP_HOST' => 'localhost',
        'APP_DEBUG' => 'true',
    ]);
    $periksa = function () use ($catatan, $web): void {
        File::delete($catatan);

        expect($web()->output())->toContain('Application up')
            ->and(File::lines($catatan)->filter()->sort()->values()->all())
            ->toBe(['App\Listeners\CatatPermintaan', 'App\Modules\Cuti\Listeners\CatatPermintaan']);
    };

    $periksa();
    // Kali kedua, aplikasi menyala dengan cache event yang sudah ada.
    foreach ([1, 2] as $kali) {
        expect(jalankanSalinanModul($this->salinan, ['artisan', 'event:cache'])->exitCode())->toBe(0);
        $periksa();
    }

    // Listener yang salah menggagalkan setiap pemindaian, jadi permintaan yang berhasil berarti tidak memindai.
    $salah = "{$this->salinan}/app/Modules/Cuti/Listeners/TanpaTipe.php";
    File::put($salah, '<?php namespace App\Modules\Cuti\Listeners; class TanpaTipe { public function handle($event) {} }');
    $periksa();

    $hasil = jalankanSalinanModul($this->salinan, ['artisan', 'event:cache']);
    expect($hasil->exitCode())->toBe(1)
        ->and($hasil->output().$hasil->errorOutput())->toContain($salah, 'parameter pertama handle() tidak bertipe event')
        // event:cache menghapus cache lama lebih dulu, jadi sekarang permintaan web memindai lagi.
        ->and($web()->output())->toContain('Modul salah susun');
});

it('menampilkan isi Filament modul di permintaan web, sebelum dan sesudah optimize', function () {
    $tulis = function (string $modul, string $folder, string $class, string $isi): void {
        File::ensureDirectoryExists("{$this->salinan}/app/Modules/{$modul}/{$folder}");
        File::put("{$this->salinan}/app/Modules/{$modul}/{$folder}/{$class}.php", "<?php namespace App\Modules\\{$modul}\\".strtr($folder, '/', '\\')."; class {$class} {$isi}");
    };
    $resource = 'extends \Filament\Resources\Resource {
        protected static ?string $slug = "pengajuan";
        public static function getPages(): array { return ["index" => \App\Modules\Cuti\Filament\Resources\Pages\ListCuti::route("/")]; }
    }';
    $tulis('Cuti', 'Filament/Resources', 'CutiResource', $resource);
    $tulis('Cuti', 'Filament/Resources/Pages', 'ListCuti', 'extends \Filament\Resources\Pages\ListRecords {
        protected static string $resource = \App\Modules\Cuti\Filament\Resources\CutiResource::class;
    }');
    $tulis('Cuti', 'Filament/Pages', 'SaldoCuti', 'extends \Filament\Pages\Page {}');
    $tulis('Cuti', 'Filament/Widgets', 'JumlahCuti', 'extends \Filament\Widgets\Widget {}');
    $tulis('Cuti', 'Listeners', 'CatatPanel', '{
        public function handle(\Illuminate\Foundation\Http\Events\RequestHandled $event): void
        {
            $panel = \Filament\Facades\Filament::getPanel("admin");
            file_put_contents(storage_path("panel.json"), json_encode(array_values([...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()])));
        }
    }');
    $cache = "{$this->salinan}/bootstrap/cache/filament/panels/admin.php";
    $web = fn (): string => jalankanSalinanModul($this->salinan, ['public/index.php'], [
        'APP_RUNNING_IN_CONSOLE' => 'false', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/pengajuan', 'HTTP_HOST' => 'localhost',
        'APP_DEBUG' => 'true',
    ])->output();
    $periksa = function () use ($web): void {
        File::delete("{$this->salinan}/storage/panel.json");

        // Alamat yang tidak terdaftar menjawab 404, bukan mengarahkan ke halaman login.
        expect($web())->toContain('/admin/login')
            // Core di salinan ini Core yang asli, jadi halamannya sendiri tidak ikut dibandingkan.
            ->and(array_values(array_filter(File::json("{$this->salinan}/storage/panel.json"), fn (string $class) => ! str_contains($class, '\Core\\'))))
            ->toEqualCanonicalizing([
                'App\Modules\Cuti\Filament\Resources\CutiResource', 'App\Modules\Cuti\Filament\Pages\SaldoCuti',
                'App\Modules\Cuti\Filament\Widgets\JumlahCuti', 'Filament\Pages\Dashboard', 'Filament\Widgets\AccountWidget',
                'App\Filament\Resources\Roles\RoleResource', 'App\Filament\Resources\Users\UserResource',
            ]);
    };

    expect($cache)->not->toBeFile();
    $periksa();
    // Kali kedua, aplikasi menyala dengan cache yang sudah ada, seperti saat deploy berikutnya.
    foreach ([1, 2] as $kali) {
        expect(jalankanSalinanModul($this->salinan, ['artisan', 'optimize'])->exitCode())->toBe(0)
            ->and($cache)->toBeFile();
        $periksa();
    }

    // Resource yang salah letak tidak terbaca di permintaan web, artinya folder modul tidak dipindai lagi.
    $gagal = function (string ...$pesan): void {
        $hasil = jalankanSalinanModul($this->salinan, ['artisan', 'optimize']);
        expect($hasil->exitCode())->toBe(1)
            ->and($hasil->output().$hasil->errorOutput())->toContain(...$pesan);
    };
    $tulis('Lembur', 'Filament/Pages', 'LemburResource', $resource);
    $periksa();
    $gagal("{$this->salinan}/app/Modules/Lembur/Filament/Pages/LemburResource.php", 'tempatnya di Filament/Resources/');

    // Setelah dipindah ke tempatnya, alamatnya sama dengan milik modul lain.
    File::deleteDirectory("{$this->salinan}/app/Modules/Lembur/Filament/Pages");
    $tulis('Lembur', 'Filament/Resources', 'LemburResource', $resource);
    $gagal('/admin/pengajuan', 'App\Modules\Cuti\Filament\Resources\CutiResource', 'App\Modules\Lembur\Filament\Resources\LemburResource');
});
