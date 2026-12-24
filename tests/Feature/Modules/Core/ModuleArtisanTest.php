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
