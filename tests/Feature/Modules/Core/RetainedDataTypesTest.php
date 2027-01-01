<?php

use App\Modules\Core\Contracts\RetainedData;
use App\Modules\Core\Exceptions\DuplicateDataType;
use App\Modules\Core\Modules\ModuleFinder;
use App\Modules\Core\Services\RetainedDataTypes;
use Illuminate\Support\Facades\File;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;

uses(MemakaiModulFiktif::class);

it('menemukan jenis data dari semua modul tanpa didaftarkan di tempat lain', function () {
    $nama = array_map(fn (RetainedData $data): string => $data->label(), app(RetainedDataTypes::class)->all());

    expect($nama)->toBe(['uji.catatan' => 'Catatan fiktif', 'uji.arsip' => 'Arsip fiktif id']);
});

it('menolak kode ganda dengan menyebut kedua class-nya', function () {
    $folder = sys_get_temp_dir().'/jenis-data-ganda-'.bin2hex(random_bytes(8));
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($folder));
    // Nama acak, karena class yang sudah dimuat tidak bisa dimuat ulang.
    $nama = 'Arsip'.bin2hex(random_bytes(8));

    foreach (['Cuti', 'Lembur'] as $modul) {
        File::ensureDirectoryExists("{$folder}/{$modul}/Services");
        File::put("{$folder}/{$modul}/Services/{$nama}.php", "<?php namespace App\Modules\\{$modul}\Services;
            final class {$nama} extends \Tests\Fixtures\ModulFiktif\Contoh\Services\DataSimpanDasar
            {
                public function type(): string { return 'uji.ganda'; }
                public function label(): string { return '{$modul}'; }
            }");
        require "{$folder}/{$modul}/Services/{$nama}.php";
    }

    expect(fn () => new RetainedDataTypes(new ModuleFinder($folder, 'App\Modules'), app())->all())->toThrow(new DuplicateDataType(
        'uji.ganda', "App\Modules\Cuti\Services\\{$nama}", "App\Modules\Lembur\Services\\{$nama}",
    ))->and(new DuplicateDataType('uji.ganda', 'A', 'B')->getMessage())->toContain('uji.ganda dipakai A dan B');
});

it('bisa memindai modul yang sungguhan, sehingga kode ganda di sana menggagalkan tes', function () {
    $sungguhan = new ModuleFinder(app_path('Modules'), 'App\Modules');

    expect(new RetainedDataTypes($sungguhan, app())->all())->toBeArray();
});
