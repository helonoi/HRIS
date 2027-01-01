<?php

use App\Modules\Core\Console\ImportRegulationParametersCommand;
use App\Modules\Core\Modules\InvalidModule;
use App\Modules\Core\Modules\ModuleFinder;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\ModulFiktif\Contoh\Console\Laporan\PerintahContoh;
use Tests\Fixtures\ModulFiktif\Contoh\Services\CatatanContoh;
use Tests\Fixtures\ModulFiktif\Penerima\Services\Arsip\ArsipPenerima;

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

it('menemukan folder Filament, dan menerima modul tanpa folder itu', function () {
    $penemu = new ModuleFinder(FOLDER_MODUL_FIKTIF, 'Tests\Fixtures\ModulFiktif');

    expect($penemu->filamentFolders())->toBe([
        FOLDER_MODUL_FIKTIF.'/Contoh/Filament' => 'Tests\Fixtures\ModulFiktif\Contoh\Filament',
        FOLDER_MODUL_FIKTIF.'/Penerima/Filament' => 'Tests\Fixtures\ModulFiktif\Penerima\Filament',
    ])->and($this->penemu->filamentFolders())->toBe([]);
});

it('menolak class Filament dengan namespace yang salah', function (string $folder) {
    mkdir("{$this->folder}/Cuti/Filament/{$folder}", recursive: true);
    ($this->tulis)("Cuti/Filament/{$folder}/Cuti.php", 'namespace App\Modules\Leave\Filament; class Cuti {}');

    expect(fn () => $this->penemu->filamentFolders())->toThrow(new InvalidModule(
        "{$this->folder}/Cuti/Filament/{$folder}/Cuti.php", 'App\Modules\Cuti\Filament\\'.strtr($folder, '/', '\\').'\Cuti',
        'isinya App\Modules\Leave\Filament\Cuti',
    ));
})->with(['Resources/Cuti/Pages', 'Pages', 'Widgets']);

it('memeriksa letak dan induk class Filament', function (string $folder, string $class, ?string $masalah) {
    // Nama acak, karena class yang sudah dimuat tidak bisa dimuat ulang.
    $nama = 'X'.bin2hex(random_bytes(8)).'Resource';
    mkdir("{$this->folder}/Cuti/Filament/{$folder}", recursive: true);
    $file = rtrim("{$this->folder}/Cuti/Filament/{$folder}", '/')."/{$nama}.php";
    $namespace = rtrim('App\Modules\Cuti\Filament\\'.strtr($folder, '/', '\\'), '\\');
    ($this->tulis)("Cuti/Filament/{$folder}/{$nama}.php", "namespace {$namespace}; ".sprintf($class, $nama).' {}');
    require $file;

    $masalah === null
        ? expect($this->penemu->filamentFolders())->toHaveCount(1)
        : expect(fn () => $this->penemu->filamentFolders())->toThrow(new InvalidModule($file, "{$namespace}\\{$nama}", $masalah));
})->with([
    'resource di Pages' => ['Pages', 'class %s extends \Filament\Resources\Resource', 'class itu resource, yang tempatnya di Filament/Resources/'],
    'resource langsung di Filament' => ['', 'class %s extends \Filament\Resources\Resource', 'class itu resource, yang tempatnya di Filament/Resources/'],
    'huruf nama folder salah' => ['resources', 'class %s extends \Filament\Resources\Resource', 'class itu resource, yang tempatnya di Filament/Resources/'],
    'halaman resource di Pages' => ['Pages', 'class %s extends \Filament\Resources\Pages\Page', 'class itu halaman resource, yang tempatnya di Filament/Resources/'],
    'halaman panel di folder resource' => ['Resources/Cuti/Pages', 'class %s extends \Filament\Pages\Page', 'class itu halaman panel, yang tempatnya di Filament/Pages/'],
    'widget di Pages' => ['Pages', 'class %s extends \Filament\Widgets\Widget', 'class itu widget, yang tempatnya di Filament/Widgets/ atau Filament/Resources/'],
    'resource tanpa induk' => ['Resources', 'class %s', 'class itu bukan turunan Filament\Resources\Resource'],
    'halaman tanpa induk' => ['Pages', 'class %s', 'class itu bukan turunan Filament\Pages\Page'],
    'widget tanpa induk' => ['Widgets', 'class %s', 'class itu bukan turunan Filament\Widgets\Widget'],
    'class abstrak' => ['Pages', 'abstract class %s', null],
    'trait' => ['Widgets', 'trait %s', null],
    'halaman resource di foldernya' => ['Resources/Cuti/Pages', 'class %s extends \Filament\Resources\Pages\Page', null],
    'widget milik resource' => ['Resources/Cuti/Widgets', 'class %s extends \Filament\Widgets\Widget', null],
    'class bantu di folder lain' => ['Exports', 'class %s', null],
]);

it('menerima class bantu di folder resource', function () {
    $nama = 'Tabel'.bin2hex(random_bytes(8));
    mkdir("{$this->folder}/Cuti/Filament/Resources/Cuti/Tables", recursive: true);
    ($this->tulis)("Cuti/Filament/Resources/Cuti/Tables/{$nama}.php", "namespace App\Modules\Cuti\Filament\Resources\Cuti\Tables; class {$nama} {}");
    require "{$this->folder}/Cuti/Filament/Resources/Cuti/Tables/{$nama}.php";

    expect($this->penemu->filamentFolders())->toHaveCount(1);
});

it('menemukan jenis data yang punya masa simpan, tanpa class abstrak dan class lain di Services/', function () {
    $penemu = new ModuleFinder(FOLDER_MODUL_FIKTIF, 'Tests\Fixtures\ModulFiktif');

    expect($penemu->retentionTypes())->toBe([CatatanContoh::class, ArsipPenerima::class])
        ->and($this->penemu->retentionTypes())->toBe([]);
});

it('menolak class di Services/ yang tidak sesuai letaknya', function () {
    mkdir("{$this->folder}/Cuti/Services");
    ($this->tulis)('Cuti/Services/ArsipCuti.php', 'namespace App\Modules\Leave\Services; class ArsipCuti {}');

    expect(fn () => $this->penemu->retentionTypes())->toThrow(new InvalidModule(
        "{$this->folder}/Cuti/Services/ArsipCuti.php", 'App\Modules\Cuti\Services\ArsipCuti', 'isinya App\Modules\Leave\Services\ArsipCuti',
    ));
});

it('menolak folder modul yang tidak ada', function () {
    expect(fn () => (new ModuleFinder("{$this->folder}/tidak-ada", 'App\Modules'))->commands())->toThrow('tidak-ada');
});
