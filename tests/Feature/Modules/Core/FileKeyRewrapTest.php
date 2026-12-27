<?php

// Semua kunci dan berkas contoh dibuat di sini. Tidak ada dokumen sungguhan.

use App\Models\User;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Files\FileCipher;
use App\Modules\Core\Files\FileCipherFailed;
use App\Modules\Core\Files\FileKeys;
use App\Modules\Core\Models\File;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;

function pasangKunciUjiBungkus(string $kunci, string ...$lama): void
{
    config(['filesystems.encryption' => ['key' => $kunci, 'previous_keys' => implode(',', $lama)]]);
}

/** Kunci berkas acak yang dibungkus dengan $kunci. Mengembalikan config ke semula. */
function bungkusUjiBungkus(string $kunci): string
{
    $semula = config('filesystems.encryption');
    pasangKunciUjiBungkus($kunci);

    try {
        return app(FileKeys::class)->wrap(random_bytes(32));
    } finally {
        config(['filesystems.encryption' => $semula]);
    }
}

/** @return list<int> Id baris yang memakai $terbungkus. Dimasukkan sekaligus, karena jumlahnya bisa ribuan. */
function barisUjiBungkus(int $jumlah, ?string $terbungkus): array
{
    $dasar = File::factory()->make(['wrapped_key' => $terbungkus])->getAttributes();
    $sebelum = (int) DB::table('files')->max('id');
    DB::table('files')->insert(array_map(fn (): array => [...$dasar, 'uuid' => fake()->unique()->uuid()], range(1, $jumlah)));

    return DB::table('files')->where('id', '>', $sebelum)->orderBy('id')->pluck('id')->all();
}

/** @return array<int, ?string> */
function kunciTersimpanUjiBungkus(): array
{
    return DB::table('files')->orderBy('id')->pluck('wrapped_key', 'id')->all();
}

/** @return array{int, string} Kode keluar dan keluarannya, yang sudah dipastikan tidak memuat kunci. */
function jalankanUjiBungkus(string $opsi = ''): array
{
    $sebelum = kunciTersimpanUjiBungkus();
    $kode = Artisan::call("berkas:bungkus-ulang-kunci {$opsi}");
    $keluaran = Artisan::output();
    $rahasia = array_filter([...$sebelum, ...kunciTersimpanUjiBungkus(), test()->baru, test()->lama, test()->lebihLama]);
    $terbaca = $keluaran.@file_get_contents(test()->folder.'/log');

    expect(array_filter($rahasia, fn (string $nilai): bool => str_contains($terbaca, str_replace('base64:', '', $nilai))))->toBe([]);

    return [$kode, $keluaran];
}

/** Menjalankan $aksi tepat setelah kueri ke-$urutan yang diawali $awalan. */
function selaUjiBungkus(string $awalan, int $urutan, Closure $aksi): void
{
    $ke = 0;
    DB::listen(function (QueryExecuted $kueri) use ($awalan, $urutan, $aksi, &$ke): void {
        if (str_starts_with($kueri->sql, $awalan) && ++$ke === $urutan) {
            $aksi();
        }
    });
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/hris-bungkus-uji-'.bin2hex(random_bytes(8));
    [$this->baru, $this->lama, $this->lebihLama] = array_map(fn (): string => 'base64:'.base64_encode(random_bytes(32)), range(1, 3));

    mkdir($this->folder);
    config([
        'filesystems.disks.berkas.root' => "{$this->folder}/disk",
        'logging.default' => 'single',
        'logging.channels.single.path' => "{$this->folder}/log",
    ]);
    pasangKunciUjiBungkus($this->baru, $this->lama, $this->lebihLama);
});

afterEach(fn () => Berkas::deleteDirectory($this->folder));

it('membuat semua berkas terbuka tanpa kunci lama, tanpa menyentuh isi dan kolom lain', function () {
    $pengunggah = User::factory()->createQuietly();
    $simpan = function (string $kunci, string $isi) use ($pengunggah): File {
        pasangKunciUjiBungkus($kunci);
        file_put_contents("{$this->folder}/sumber", "%PDF-1.7\n{$isi}\n%%EOF\n");

        return app(FileVault::class)->store("{$this->folder}/sumber", User::class, $pengunggah);
    };
    $files = [$simpan($this->lama, 'biasa'), $simpan($this->lebihLama, 'terhapus'), $simpan($this->lama, 'kedaluwarsa'), $simpan($this->baru, 'terkini')];
    $files[1]->delete();
    DB::table('files')->where('id', $files[2]->id)->update(['expires_at' => '2020-01-01 00:00:00+00']);
    DB::table('files')->update(['updated_at' => '2020-01-01 00:00:00+00']);
    $lain = fn (): array => DB::table('files')->orderBy('id')->get()->map(fn (stdClass $baris) => [...(array) $baris, 'wrapped_key' => null])->all();
    $disk = fn (): array => array_map(fn (string $jalur): array => [hash_file('sha256', $jalur), filemtime($jalur), fileinode($jalur)], glob("{$this->folder}/disk/*"));
    [$kolomLama, $diskLama, $kunciLama] = [$lain(), $disk(), kunciTersimpanUjiBungkus()];

    pasangKunciUjiBungkus($this->baru, $this->lama, $this->lebihLama);
    [$kode, $keluaran] = jalankanUjiBungkus();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dibungkus ulang: 3', 'sekarang: 1', 'Gagal: 0')->not->toContain('belum boleh dicabut')
        ->and($lain())->toBe($kolomLama)
        ->and($disk())->toHaveCount(4)->toBe($diskLama)
        ->and(kunciTersimpanUjiBungkus()[$files[3]->id])->toBe($kunciLama[$files[3]->id])
        ->and(DB::table('audits')->count())->toBe(0);

    pasangKunciUjiBungkus($this->baru);
    $buka = fn (File $file, string $uuid): string => implode('', iterator_to_array(
        app(FileCipher::class)->open(fopen("{$this->folder}/disk/{$file->uuid}", 'rb'), kunciTersimpanUjiBungkus()[$file->id], $uuid),
    ));

    foreach (['biasa', 'terhapus', 'kedaluwarsa', 'terkini'] as $urutan => $isi) {
        expect($buka($files[$urutan], $files[$urutan]->uuid))->toBe("%PDF-1.7\n{$isi}\n%%EOF\n");
    }

    // Isinya tetap terikat ke uuid berkasnya sendiri.
    expect(fn () => $buka($files[0], $files[1]->uuid))->toThrow(FileCipherFailed::class, 'uuid');
});

it('melanjutkan sisanya setelah terputus, tanpa menulis ulang yang sudah selesai', function () {
    // Lebih dari dua tahap, dengan sisa satu baris di tahap terakhir.
    barisUjiBungkus(1_001, bungkusUjiBungkus($this->lama));
    selaUjiBungkus('update', 601, fn () => throw new LogicException('terputus'));

    expect(fn () => Artisan::call('berkas:bungkus-ulang-kunci'))->toThrow(LogicException::class, 'terputus');
    $sebagian = kunciTersimpanUjiBungkus();
    expect(array_unique($sebagian))->toHaveCount(602);

    $jumlah = ['select' => 0, 'update' => 0];
    DB::listen(function (QueryExecuted $kueri) use (&$jumlah): void {
        if (str_contains($kueri->sql, 'order by "id" asc limit')) {
            $jumlah['select']++;
        }
        $jumlah['update'] += (int) str_starts_with($kueri->sql, 'update');
    });
    [$kode, $keluaran] = jalankanUjiBungkus();
    $selesai = kunciTersimpanUjiBungkus();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dibungkus ulang: 400', 'sekarang: 601', 'Gagal: 0', 'Jalankan sekali lagi')
        ->and($jumlah)->toBe(['select' => 3, 'update' => 400])
        ->and(array_slice($selesai, 0, 601))->toBe(array_slice($sebagian, 0, 601));

    // Sebuah worker dengan cache config lama masih menyimpan berkas setelah perintahnya selesai.
    barisUjiBungkus(1, bungkusUjiBungkus($this->lama));
    expect(jalankanUjiBungkus())->toBe([0, "Dibungkus ulang: 1\nSudah memakai FILES_KEY yang sekarang: 1001\nGagal: 0\nJalankan sekali lagi sebelum mencabut kunci lama, sampai jumlah yang dibungkus ulang 0.\n"]);

    pasangKunciUjiBungkus($this->baru);
    [$kode, $keluaran] = jalankanUjiBungkus();
    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dibungkus ulang: 0', 'sekarang: 1002', 'FILES_PREVIOUS_KEYS kosong')->not->toContain('Jalankan sekali lagi');
});

it('melaporkan id yang gagal tanpa menghentikan berkas lain, dan melewati yang isinya sudah dihapus', function () {
    [$rusak] = barisUjiBungkus(1, 'kunci-fiktif');
    [$asing] = barisUjiBungkus(1, bungkusUjiBungkus('base64:'.base64_encode(random_bytes(32))));
    // Terbungkus dengan sah, tetapi isinya bukan kunci berkas.
    [$pendek] = barisUjiBungkus(1, app(FileKeys::class)->wrap('pendek'));
    [$dihapus] = barisUjiBungkus(1, null);
    [$baik] = barisUjiBungkus(1, bungkusUjiBungkus($this->lama));
    $semula = kunciTersimpanUjiBungkus();

    [$kode, $keluaran] = jalankanUjiBungkus();
    $sekarang = kunciTersimpanUjiBungkus();

    expect($kode)->toBe(1)
        ->and($keluaran)->toContain('Dibungkus ulang: 1', 'sekarang: 0', 'Gagal: 3', "yang gagal: {$rusak}, {$asing}, {$pendek}\n", 'Kunci lama belum boleh dicabut')
        ->and($sekarang[$dihapus])->toBeNull()
        ->and($sekarang[$baik])->not->toBe($semula[$baik])
        ->and(array_diff_key($sekarang, [$baik => 0]))->toBe(array_diff_key($semula, [$baik => 0]));
});

it('tetap terbaca bila yang gagal banyak', function () {
    $id = barisUjiBungkus(103, 'kunci-fiktif');

    expect(jalankanUjiBungkus()[1])->toContain('Gagal: 103', implode(', ', array_slice($id, 0, 100)).', dan 3 lagi')
        ->and(jalankanUjiBungkus('-v')[1])->toContain(implode(', ', $id)."\n");
});

it('memakai nilai terbaru bila barisnya berubah setelah dibaca', function () {
    $lama = bungkusUjiBungkus($this->lama);
    [$dihapus, $prosesLain, $diganti] = barisUjiBungkus(3, $lama);
    $terkini = app(FileKeys::class)->wrap(random_bytes(32));
    $gantiLama = bungkusUjiBungkus($this->lebihLama);
    $ubah = fn (int $id, ?string $nilai) => DB::table('files')->where('id', $id)->update(['wrapped_key' => $nilai]);
    // Di antara perintahnya membaca satu tahap dan memproses baris pertamanya.
    selaUjiBungkus('select "id", "wrapped_key"', 1, function () use ($ubah, $dihapus, $prosesLain, $diganti, $terkini, $gantiLama) {
        $ubah($dihapus, null);
        $ubah($prosesLain, $terkini);
        $ubah($diganti, $gantiLama);
    });

    [$kode, $keluaran] = jalankanUjiBungkus();
    $sekarang = kunciTersimpanUjiBungkus();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dibungkus ulang: 1', 'sekarang: 1', 'Gagal: 0')
        ->and($sekarang[$dihapus])->toBeNull()
        ->and($sekarang[$prosesLain])->toBe($terkini)
        ->and(app(FileKeys::class)->unwrap($sekarang[$diganti]) === app(FileKeys::class)->unwrap($gantiLama))->toBeTrue()
        ->and(app(FileKeys::class)->rewrap($sekarang[$diganti]))->toBeNull();
});

it('tidak membocorkan kunci bila database menolak di tengah', function () {
    $terbungkus = bungkusUjiBungkus($this->lama);
    barisUjiBungkus(1, $terbungkus);
    DB::statement('alter table files add constraint uji_bungkus_tolak check (wrapped_key is null) not valid');
    $abaikanArgumen = ini_set('zend.exception_ignore_args', '0');

    try {
        Artisan::call('berkas:bungkus-ulang-kunci');
        $galat = null;
    } catch (QueryException $galat) {
        report($galat);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $abaikanArgumen);
    }

    expect($galat.file_get_contents("{$this->folder}/log"))->toContain('uji_bungkus_tolak')->not->toContain($terbungkus)
        ->not->toContain('eyJpdiI6I');
});

it('berhenti sebelum mengubah apa pun bila kuncinya salah', function (string $kunci, array $lama, string $pesan) {
    barisUjiBungkus(2, bungkusUjiBungkus($this->lama));
    $semula = kunciTersimpanUjiBungkus();
    pasangKunciUjiBungkus($kunci, ...$lama);

    [$kode, $keluaran] = jalankanUjiBungkus();

    expect($kode)->toBe(1)
        ->and($keluaran)->toContain($pesan, 'Belum ada kunci berkas yang diubah')->not->toContain('Gagal: ')
        ->and(kunciTersimpanUjiBungkus())->toBe($semula);
})->with([
    'kosong' => ['', [], 'FILES_KEY kosong atau salah bentuk'],
    'rusak' => ['base64:rusak', [], 'FILES_KEY kosong atau salah bentuk'],
    'kunci lama rusak' => [fn () => $this->baru, ['rusak'], 'FILES_PREVIOUS_KEYS kosong atau salah bentuk'],
    'sama dengan APP_KEY' => [fn () => config('app.key'), [], 'FILES_KEY sama dengan APP_KEY'],
]);
