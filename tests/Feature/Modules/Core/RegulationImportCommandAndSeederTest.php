<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Exceptions\InvalidRegulationFile;
use App\Modules\Core\Exceptions\RegulationImportFailed;
use Database\Seeders\RegulationParameterSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    // Folder database sementara, supaya jalur bawaan diuji tanpa menyentuh database/data/regulasi/.
    $this->folder = sys_get_temp_dir().'/regulasi-perintah-'.Str::uuid();
    $this->bawaan = "{$this->folder}/data/regulasi/parameter_regulasi.json";
    File::makeDirectory(dirname($this->bawaan), recursive: true);
    app()->useDatabasePath($this->folder);

    $this->contoh = base_path('tests/Fixtures/regulasi-fiktif/parameter_regulasi.json');

    // Tiap argumen menjadi satu baris: baris pertama file contoh dengan kolom yang diganti.
    $this->tulisBawaan = function (array ...$ganti): void {
        $dasar = File::json($this->contoh)['parameter'][0];
        $baris = array_map(fn (array $kolom): array => [...$dasar, ...$kolom], $ganti);
        File::put($this->bawaan, json_encode(['skema' => 1, 'jumlah' => count($baris), 'parameter' => $baris], JSON_THROW_ON_ERROR));
    };

    // Termasuk id dan waktu impor, jadi impor ulang dengan isi yang sama pun ketahuan.
    $this->isiTabel = fn (): string => DB::table('regulation_parameters')->orderBy('id')->get()->toJson();
});

afterEach(fn () => File::deleteDirectory($this->folder));

describe('regulasi:impor', function () {
    it('mengisi tabel dan mencetak ringkasan', function (string $perintah) {
        copy($this->contoh, $this->bawaan);

        expect(Artisan::call(str_replace('{contoh}', $this->contoh, $perintah)))->toBe(0)
            ->and(Artisan::output())->toContain('3 baris', '2 kode', hash_file('sha256', $this->contoh))
            ->and(DB::table('regulation_parameters')->orderBy('id')->pluck('nilai')->all())
            ->toBe(['0.1234567890123456789', '2.5', '-3']);
    })->with(['dari --file' => 'regulasi:impor --file={contoh}', 'dari file bawaan' => 'regulasi:impor']);

    it('menolak file tanpa mengubah tabel', function (string $opsi, string $masalah) {
        // File bawaannya sah, supaya ketahuan bila opsi yang salah diam-diam jatuh ke sana.
        copy($this->contoh, $this->bawaan);
        File::put("{$this->folder}/rusak.json", '{"skema": 1');
        Artisan::call('regulasi:impor');
        $lama = ($this->isiTabel)();

        expect(Artisan::call('regulasi:impor '.str_replace('{folder}', $this->folder, $opsi)))->toBe(1)
            ->and(Artisan::output())->toContain('File parameter regulasi ditolak', $masalah)
            ->and(DB::table('regulation_parameters')->count())->toBe(3)
            ->and(($this->isiTabel)())->toBe($lama);
    })->with([
        'rusak' => ['--file={folder}/rusak.json', 'bukan JSON yang sah'],
        'tidak ada' => ['--file={folder}/tidak-ada.json', '/tidak-ada.json'],
        'opsi kosong' => ['--file=', 'tidak ada atau tidak bisa dibaca'],
        'opsi tanpa nilai' => ['--file', 'tidak ada atau tidak bisa dibaca'],
    ]);

    it('mencetak semua masalah apa adanya, juga kode yang mirip tag konsol', function () {
        ($this->tulisBawaan)(
            ['kode' => 'contoh.<error>satu</error>', 'nilai' => null],
            ['kode' => 'contoh.<fg=tidak-ada>dua', 'satuan' => null],
        );

        expect(Artisan::call('regulasi:impor'))->toBe(1)
            ->and(Artisan::output())->toContain(
                "baris 1: contoh.<error>satu</error>: kolom 'nilai' kosong",
                "baris 2: contoh.<fg=tidak-ada>dua: kolom 'satuan' kosong",
            );
    });

    it('hanya mencetak pesan tanpa isi baris bila database menolaknya', function (string $perintah) {
        Artisan::call('regulasi:impor', ['--file' => $this->contoh]);
        $lama = ($this->isiTabel)();
        ($this->tulisBawaan)(['nilai' => str_repeat('7', 140_000)]);

        expect(Artisan::call($perintah))->toBe(1)
            ->and(Artisan::output())->toBe((new RegulationImportFailed('22003'))->getMessage()."\n")
            ->and(DB::table('regulation_parameters')->count())->toBe(3)
            ->and(($this->isiTabel)())->toBe($lama);
    })->with(['regulasi:impor', 'regulasi:impor -v', 'regulasi:impor -vvv']);
});

describe('RegulationParameterSeeder', function () {
    it('ikut berjalan lewat DatabaseSeeder', function () {
        copy($this->contoh, $this->bawaan);

        expect(Artisan::call('db:seed'))->toBe(0)
            ->and(DB::table('regulation_parameters')->count())->toBe(3);
    });

    it('memperingatkan lalu lanjut bila file belum ada', function () {
        expect(Artisan::call('db:seed'))->toBe(0)
            ->and(Artisan::output())->toContain("{$this->bawaan} belum ada")
            ->and(DB::table('regulation_parameters')->count())->toBe(0);
    });

    it('memakai jalur dari argumen dan berjalan tanpa objek perintah', function () {
        $seeder = new RegulationParameterSeeder;
        $seeder->run($this->contoh);
        $lama = ($this->isiTabel)();
        $seeder->run("{$this->folder}/tidak-ada.json");

        expect(DB::table('regulation_parameters')->count())->toBe(3)
            ->and(($this->isiTabel)())->toBe($lama);
    });

    it('gagal tanpa mengubah tabel bila file ada tetapi tidak bisa dipakai', function (string $keadaan, string $galat) {
        Artisan::call('regulasi:impor', ['--file' => $this->contoh]);
        $lama = ($this->isiTabel)();

        match ($keadaan) {
            'rusak' => File::put($this->bawaan, '{"skema": 1'),
            'folder' => mkdir($this->bawaan),
            'tautan putus' => symlink("{$this->folder}/tidak-ada.json", $this->bawaan),
            'ditolak database' => ($this->tulisBawaan)(['nilai' => str_repeat('7', 140_000)]),
        };

        expect(fn () => Artisan::call('db:seed'))->toThrow($galat)
            ->and(DB::table('regulation_parameters')->count())->toBe(3)
            ->and(($this->isiTabel)())->toBe($lama);
    })->with([
        ['rusak', InvalidRegulationFile::class],
        ['folder', InvalidRegulationFile::class],
        ['tautan putus', InvalidRegulationFile::class],
        ['ditolak database', RegulationImportFailed::class],
    ]);
});
