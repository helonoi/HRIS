<?php

use App\Modules\Core\Console\ImportRegulationParametersCommand;
use App\Modules\Core\Modules\InvalidModule;
use App\Modules\Core\Modules\ModuleFinder;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\ModulFiktif\Contoh\Console\Laporan\PerintahContoh;

const FOLDER_MODUL_FIKTIF = __DIR__.'/../../../Fixtures/ModulFiktif';

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/penemuan-modul-'.bin2hex(random_bytes(8));
    mkdir("{$this->folder}/Cuti/Console", recursive: true);

    $this->penemu = new ModuleFinder($this->folder, 'App\Modules');
    $this->tulis = fn (string $file, string $isi) => file_put_contents("{$this->folder}/{$file}", "<?php\n{$isi}");
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->folder));

it('menemukan perintah dan jadwal, tanpa class abstrak, interface, trait, dan class yang bukan perintah', function () {
    $penemu = new ModuleFinder(FOLDER_MODUL_FIKTIF, 'Tests\Fixtures\ModulFiktif');

    expect($penemu->commands())->toBe([PerintahContoh::class])
        ->and($penemu->scheduleFiles())->toBe([FOLDER_MODUL_FIKTIF.'/Contoh/Routes/console.php']);
});

it('menerima modul kosong dan modul tanpa salah satu foldernya', function () {
    mkdir("{$this->folder}/Kosong");
    mkdir("{$this->folder}/Jadwal/Routes", recursive: true);
    ($this->tulis)('Jadwal/Routes/console.php', '');
    // Hanya Console/ dan Routes/ langsung di bawah modul yang dibaca.
    mkdir("{$this->folder}/Cuti/Services/Console", recursive: true);
    mkdir("{$this->folder}/Cuti/Services/Routes");
    ($this->tulis)('Cuti/Services/Console/Lain.php', '');
    ($this->tulis)('Cuti/Services/Routes/console.php', '');

    expect($this->penemu->commands())->toBe([])
        ->and($this->penemu->scheduleFiles())->toBe(["{$this->folder}/Jadwal/Routes/console.php"]);
});

it('menolak class yang tidak sesuai letaknya', function (string $isi, string $ditemukan) {
    ($this->tulis)('Cuti/Console/HitungCuti.php', $isi);

    expect(fn () => $this->penemu->commands())->toThrow(new InvalidModule(
        "{$this->folder}/Cuti/Console/HitungCuti.php", 'App\Modules\Cuti\Console\HitungCuti', $ditemukan,
    ));
})->with([
    'namespace salah' => ['namespace App\Modules\Leave\Console; class HitungCuti {}', 'isinya App\Modules\Leave\Console\HitungCuti'],
    'tanpa namespace' => ['class HitungCuti {}', 'isinya HitungCuti'],
    'nama class salah' => ['namespace App\Modules\Cuti\Console; class Hitung {}', 'isinya App\Modules\Cuti\Console\Hitung'],
    'nama enum salah' => ['namespace App\Modules\Cuti\Console; enum Hitung {}', 'isinya App\Modules\Cuti\Console\Hitung'],
    'huruf nama class salah' => ['namespace App\Modules\Cuti\Console; class Hitungcuti {}', 'isinya App\Modules\Cuti\Console\Hitungcuti'],
    'huruf namespace salah' => ['namespace App\Modules\cuti\Console; class HitungCuti {}', 'isinya App\Modules\cuti\Console\HitungCuti'],
    'tanpa class' => ['namespace App\Modules\Cuti\Console; $a = [Contoh::class, new class {}]; // class HitungCuti', 'isinya tanpa class'],
    // Memuat file seperti ini berakhir dengan "Cannot declare class", yang tidak bisa ditangkap.
    'salinan perintah modul lain yang sudah dimuat' => [
        'namespace App\Modules\Core\Console; class ImportRegulationParametersCommand {}',
        'isinya '.ImportRegulationParametersCommand::class,
    ],
]);

it('menolak class yang benar tetapi tidak bisa dimuat', function () {
    ($this->tulis)('Cuti/Console/HitungCuti.php', 'namespace App\Modules\Cuti\Console; class HitungCuti {}');

    expect(fn () => $this->penemu->commands())->toThrow(InvalidModule::class, 'composer dump-autoload');
});

it('menemukan folder listener, dan menerima class abstrak serta modul tanpa Listeners/', function () {
    $penemu = new ModuleFinder(FOLDER_MODUL_FIKTIF, 'Tests\Fixtures\ModulFiktif');

    expect($penemu->listenerPaths())->toBe([FOLDER_MODUL_FIKTIF.'/Contoh/Listeners', FOLDER_MODUL_FIKTIF.'/Penerima/Listeners'])
        ->and($this->penemu->listenerPaths())->toBe([]);
});

it('menolak listener dengan namespace yang salah', function () {
    mkdir("{$this->folder}/Cuti/Listeners");
    ($this->tulis)('Cuti/Listeners/CatatCuti.php', 'namespace App\Modules\Leave\Listeners; class CatatCuti {}');

    expect(fn () => $this->penemu->listenerPaths())->toThrow(new InvalidModule(
        "{$this->folder}/Cuti/Listeners/CatatCuti.php", 'App\Modules\Cuti\Listeners\CatatCuti', 'isinya App\Modules\Leave\Listeners\CatatCuti',
    ));
});

it('menolak listener yang dilewati Laravel tanpa pesan', function (string $awalan, string $isi, string $masalah) {
    // Nama acak, karena class yang sudah dimuat tidak bisa dimuat ulang.
    $nama = $awalan.bin2hex(random_bytes(8));
    mkdir("{$this->folder}/Cuti/Listeners");
    ($this->tulis)("Cuti/Listeners/{$nama}.php", "namespace App\Modules\Cuti\Listeners; class {$nama} { {$isi} }");
    require "{$this->folder}/Cuti/Listeners/{$nama}.php";

    expect(fn () => $this->penemu->listenerPaths())->toThrow(new InvalidModule(
        "{$this->folder}/Cuti/Listeners/{$nama}.php", "App\Modules\Cuti\Listeners\\{$nama}", $masalah,
    ));
})->with([
    'tanpa tipe' => ['Catat', 'public function handle($event) {}', 'parameter pertama handle() tidak bertipe event'],
    'tipe bukan class' => ['Catat', 'public function handle(object $event) {}', 'parameter pertama handle() tidak bertipe event'],
    'tanpa parameter' => ['Catat', 'public function __invoke() {}', 'parameter pertama __invoke() tidak bertipe event'],
    'salah satu method tanpa tipe' => [
        'Catat', 'public function handle(\stdClass $event) {} public function handleLain($event) {}',
        'parameter pertama handleLain() tidak bertipe event',
    ],
    'event tidak ada, misalnya lupa use' => [
        'Catat', 'public function handle(\stdClass|CutiDisetujui $event) {}', 'event App\Modules\Cuti\Listeners\CutiDisetujui di handle() tidak ada',
    ],
    'tanpa method public' => ['Catat', 'protected function handle(\stdClass $event) {}', 'tidak ada method public handle() atau __invoke()'],
    'garis bawah di nama' => [
        'Catat_', 'public function handle(\stdClass $event) {}', 'nama class atau foldernya memuat garis bawah, sehingga tidak ditemukan Laravel',
    ],
]);

it('menolak folder modul yang tidak ada', function () {
    expect(fn () => (new ModuleFinder("{$this->folder}/tidak-ada", 'App\Modules'))->commands())->toThrow('tidak-ada');
});
