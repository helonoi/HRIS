<?php

// Semua kunci dan nomor dibuat acak. NIK berkode wilayah 99, yang tidak ada.

use App\Modules\Core\Encryption\EncryptedModels;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom as Alat;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\Arsip;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\ArsipBerekening;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\Laporan\Setoran;

/** @return array<string, list<string>> */
function kolomTemuanUjiKunci(EncryptedModels $models): array
{
    return collect($models->all())->mapWithKeys(fn (array $satu): array => [$satu[0]::class => $satu[1]])->all();
}

it('menemukan kolom terenkripsi di semua model aplikasi', function () {
    $temuan = kolomTemuanUjiKunci(app(EncryptedModels::class));

    expect($temuan[Employee::class])->toBe(Alat::KOLOM_KARYAWAN);

    // Setiap kolom terenkripsi di database punya pasangan `_index`, jadi tidak ada tabel yang terlewat.
    $diDatabase = DB::table('information_schema.columns')->where('table_schema', 'public')->where('column_name', 'like', '%\_index')
        ->get()->map(fn (stdClass $kolom): string => "{$kolom->table_name}.".substr($kolom->column_name, 0, -6));
    $diModel = collect($temuan)->flatMap(fn (array $kolom, string $class): array => array_map(fn (string $satu): string => new $class()->getTable().".{$satu}", $kolom));

    expect($diModel->sort()->values()->all())->toBe($diDatabase->sort()->values()->all());
});

it('menemukan model di subfolder, dan menyebut setiap kolom sekali saja', function () {
    Alat::pakaiTabelFiktif();

    expect(kolomTemuanUjiKunci(app(EncryptedModels::class)))
        ->toBe([Arsip::class => ['nik'], ArsipBerekening::class => ['rekening'], Setoran::class => ['rekening']]);
});

it('gagal bila ada model yang tidak bisa dimuat atau tidak ada yang ditemukan', function (string $file, string $isi, string $pesan) {
    $folder = sys_get_temp_dir().'/hris-model-uji-'.bin2hex(random_bytes(8));
    mkdir($folder);
    file_put_contents("{$folder}/{$file}", $isi);

    try {
        expect(fn () => new EncryptedModels($folder, 'UjiKunciTanpaClass')->all())->toThrow(LogicException::class, $pesan);
    } finally {
        Berkas::deleteDirectory($folder);
    }
})->with([
    'salah nama class' => ['Karyawan.php', '<?php class Pegawai {}', 'UjiKunciTanpaClass\Karyawan tidak bisa dimuat'],
    'tanpa model' => ['catatan.txt', '', 'Tidak ada model dengan kolom terenkripsi'],
]);

it('melaporkan semua nilai cocok, dan hanya membaca', function () {
    Employee::factory()->create();
    Employee::factory()->foreigner()->create();
    DB::table('employees')->insert(['nik' => null, 'nik_index' => null, ...Employee::factory()->foreigner()->make(['bpjs_health_number' => null])->getAttributes()]);
    $kueri = [];
    DB::listen(function (QueryExecuted $satu) use (&$kueri): void {
        $kueri[] = strtok($satu->sql, ' ');
    });

    $hasil = fn (string $kolom, int $cocok, string $tabel = 'employees'): string => "{$tabel}.{$kolom}: {$cocok} cocok, 0 tidak terbuka, 0 salah format, 0 index tidak cocok, 0 masih memakai kunci lama\n";
    [$kode, $keluaran] = Alat::jalankan('data-pribadi:periksa');

    expect($kode)->toBe(0)
        ->and($keluaran)->toBe($hasil('case_number', 0, 'retention_holds').$hasil('nik', 1).$hasil('bpjs_health_number', 2).$hasil('bpjs_employment_number', 3)
            .$hasil('passport_number', 2).$hasil('residence_permit_number', 2).$hasil('npwp_number', 0))
        ->and(array_unique($kueri))->toBe(['select']);
});

it('membedakan tiap masalah, juga di baris yang terhapus lunak atau tersaring', function () {
    Alat::pakaiTabelFiktif();
    $lama = Alat::kunci();
    $nik = fn (): string => fake()->unique()->numerify('99##############');
    $buat = fn (array $ubah = []): int => tap(ArsipBerekening::create(['nik' => $nik()]), fn (Model $m) => DB::table('uji_kunci_arsip')->where('id', $m->id)->update(['deleted_at' => null, ...$ubah]))->id;

    $buat();
    config(['pii.previous_keys' => $lama]);
    $buat(['nik' => $lamaKe = Alat::denganKunci(['key' => $lama, 'previous_keys' => ''], fn (): string => new PiiCipher()->encrypt('9971064506900007')),
        'nik_index' => new PiiCipher()->blindIndex('nik', '9971064506900007')]);
    $asing = $buat(['nik' => Alat::denganKunci(['key' => Alat::kunci()], fn (): string => new PiiCipher()->encrypt($nik())), 'deleted_at' => now()]);
    $polos = $buat(['nik' => $nik(), 'rahasia' => true]);
    // Salah format di dua kunci: yang memakai kunci lama tetap harus terhitung.
    $pendek = $buat(['nik' => new PiiCipher()->encrypt('9971'), 'nik_index' => new PiiCipher()->blindIndex('nik', '9971')]);
    $pendekLama = $buat(['nik' => Alat::denganKunci(['key' => $lama, 'previous_keys' => ''], fn (): string => new PiiCipher()->encrypt('997'))]);
    $tertukar = $buat(['nik_index' => hash('sha256', 'lain')]);
    $tanpaIndex = $buat(['nik_index' => null]);
    $tanpaNilai = $buat(['nik' => null]);
    Setoran::create(['kode' => 'S-1', 'rekening' => '9900112233']);
    DB::table('uji_kunci_setoran')->update(['rekening_index' => hash('sha256', 'lain')]);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:periksa');

    expect($kode)->toBe(1)->and($lamaKe)->not->toBeEmpty()
        ->and($keluaran)->toContain(
            'uji_kunci_arsip.nik: 2 cocok, 2 tidak terbuka, 2 salah format, 3 index tidak cocok, 2 masih memakai kunci lama',
            'uji_kunci_arsip.rekening: 0 cocok, 0 tidak terbuka',
            'uji_kunci_setoran.rekening: 0 cocok, 0 tidak terbuka, 0 salah format, 1 index tidak cocok',
            "Id yang tidak terbuka di uji_kunci_arsip.nik: {$asing}, {$polos}\n",
            "Id yang salah format di uji_kunci_arsip.nik: {$pendek}, {$pendekLama}\n",
            "Id yang index tidak cocok di uji_kunci_arsip.nik: {$tertukar}, {$tanpaIndex}, {$tanpaNilai}\n",
            "Id yang index tidak cocok di uji_kunci_setoran.rekening: S-1\n",
            'Kunci di PII_PREVIOUS_KEYS belum boleh dicabut', 'Kunci lama belum boleh dicabut',
        );
});

it('tetap sukses, tetapi memperingatkan, bila hanya kunci lamanya yang masih dipakai', function () {
    Alat::karyawan(1);
    config(['pii.previous_keys' => config('pii.key'), 'pii.key' => Alat::kunci()]);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:periksa');

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('employees.nik: 1 cocok', '1 masih memakai kunci lama', 'PII_PREVIOUS_KEYS belum boleh dicabut')
        ->not->toContain('bermasalah')->not->toContain('hitung-ulang-index');
});

it('menemukan PII_INDEX_KEY yang diganti tanpa prosedur', function () {
    $id = Alat::karyawan(103);
    config(['pii.index_key' => Alat::kunci()]);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:periksa');

    expect($kode)->toBe(1)
        ->and($keluaran)->toContain('employees.nik: 0 cocok, 0 tidak terbuka, 0 salah format, 103 index tidak cocok',
            'Id yang index tidak cocok di employees.nik: '.implode(', ', array_slice($id, 0, 100)).', dan 3 lagi (semuanya tampil dengan -v)',
            'diperbaiki dengan data-pribadi:hitung-ulang-index')
        ->and(Alat::jalankan('data-pribadi:periksa -v')[1])->toContain(implode(', ', $id)."\n");
});

it('berhenti sebelum membaca atau mengubah apa pun bila kuncinya salah', function (string $perintah, array $kunci, string $pesan) {
    Alat::karyawan(1);
    $semula = DB::table('employees')->get()->all();
    config(array_combine(array_map(fn (string $nama): string => "pii.{$nama}", array_keys($kunci)), $kunci));
    $kueri = 0;
    DB::listen(function () use (&$kueri): void {
        $kueri++;
    });

    $kode = $this->artisan($perintah)->expectsOutputToContain($pesan)->expectsOutputToContain('berhenti sebelum membaca atau mengubah data')->run();

    expect($kode)->toBe(1)->and($kueri)->toBe(0)
        ->and(DB::table('employees')->get()->all())->toEqual($semula);
})->with(['data-pribadi:periksa', 'data-pribadi:enkripsi-ulang', 'data-pribadi:hitung-ulang-index'])->with([
    'kosong' => [['key' => ''], 'PII_KEY kosong'],
    'rusak' => [['key' => 'base64:rusak'], 'PII_KEY salah bentuk'],
    'kunci lama rusak' => [['previous_keys' => 'rusak'], 'PII_PREVIOUS_KEYS urutan ke-1 salah bentuk'],
    'kunci index kosong' => [['index_key' => null], 'PII_INDEX_KEY kosong'],
]);
