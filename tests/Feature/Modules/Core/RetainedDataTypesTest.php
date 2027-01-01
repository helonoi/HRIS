<?php

use App\Modules\Core\Contracts\RetainedData;
use App\Modules\Core\Contracts\RetentionType;
use App\Modules\Core\Exceptions\DuplicateDataType;
use App\Modules\Core\Exceptions\InvalidDataType;
use App\Modules\Core\Modules\ModuleFinder;
use App\Modules\Core\Services\RetainedDataTypes;
use Illuminate\Support\Facades\File;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;
use Tests\Fixtures\ModulFiktif\Contoh\Services\DataSimpanDasar;
use Tests\TestCase;

uses(MemakaiModulFiktif::class);

/** Menulis dan memuat satu class jenis data di modul sementara. Mengembalikan nama class-nya. */
function tulisJenisData(TestCase $tes, string $modul, array $isi = [], string $interface = RetainedData::class): string
{
    // Nama acak, karena class yang sudah dimuat tidak bisa dimuat ulang.
    $nama = 'Jenis'.bin2hex(random_bytes(8));
    $method = '';

    foreach (['type' => 'uji.baru', 'label' => 'Baru', 'startDescription' => 'sejak dibuat', ...$isi] as $bagian => $teks) {
        $method .= "public function {$bagian}(): string { return ".var_export($teks, true).'; } ';
    }

    $induk = $interface === RetainedData::class ? 'extends \\'.DataSimpanDasar::class : "implements \\{$interface}";
    File::ensureDirectoryExists("{$tes->folder}/{$modul}/Services");
    File::put("{$tes->folder}/{$modul}/Services/{$nama}.php", "<?php namespace App\Modules\\{$modul}\Services; final class {$nama} {$induk} { {$method} }");
    require "{$tes->folder}/{$modul}/Services/{$nama}.php";

    return "App\Modules\\{$modul}\Services\\{$nama}";
}

/** @return array<string, RetentionType> */
function jenisDataDi(string $folder): array
{
    return new RetainedDataTypes(new ModuleFinder($folder, 'App\Modules'), app())->all();
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/jenis-data-'.bin2hex(random_bytes(8));
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->folder));
});

it('menemukan jenis data dari semua modul tanpa didaftarkan di tempat lain', function () {
    $jenis = app(RetainedDataTypes::class)->all();

    expect(array_map(fn (RetentionType $data): string => $data->label(), $jenis))->toBe(['uji.catatan' => 'Catatan fiktif', 'uji.arsip' => 'Arsip fiktif id'])
        ->and(array_map(fn (RetentionType $data): string => $data->startDescription(), $jenis))
        ->toBe(['uji.catatan' => 'sejak catatan dibuat', 'uji.arsip' => 'sejak arsip ditutup']);
});

it('menolak kode ganda dengan menyebut kedua class-nya', function () {
    [$cuti, $lembur] = [tulisJenisData($this, 'Cuti'), tulisJenisData($this, 'Lembur')];

    expect(fn () => jenisDataDi($this->folder))->toThrow(new DuplicateDataType('uji.baru', $cuti, $lembur))
        ->and(new DuplicateDataType('uji.ganda', 'A', 'B')->getMessage())->toContain('uji.ganda dipakai A dan B');
});

it('menolak class yang hanya memakai interface induk, karena tidak ada yang menghapus datanya', function () {
    $class = tulisJenisData($this, 'Cuti', interface: RetentionType::class);

    expect(fn () => jenisDataDi($this->folder))->toThrow(InvalidDataType::class, "{$class} hanya memakai RetentionType");
});

it('menolak jenis data yang keterangannya kosong', function (array $isi, string $masalah) {
    $class = tulisJenisData($this, 'Cuti', $isi);

    expect(fn () => jenisDataDi($this->folder))->toThrow(new InvalidDataType($class, $masalah));
})->with([
    'kode' => [['type' => ''], 'belum menyebut kodenya'],
    'nama' => [['label' => ' '], 'belum menyebut namanya'],
    'awal masa simpan' => [['startDescription' => "\n"], 'belum menyebut sejak kapan masa simpannya dihitung'],
]);

it('bisa memindai modul yang sungguhan, sehingga kode ganda di sana menggagalkan tes', function () {
    expect(jenisDataDi(app_path('Modules')))->toBeArray();
});
