<?php

// Semua kunci dan nomor dibuat acak. NIK berkode wilayah 99, yang tidak ada.

use App\Modules\Core\Encryption\CleanedPdoException;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom as Alat;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\ArsipBerekening;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\Laporan\Setoran;

/** @return array<string, mixed> Isi semua tabel yang punya kolom terenkripsi. */
function isiTabelUjiKunci(string ...$tabel): array
{
    return array_map(fn (string $satu): array => DB::table($satu)->orderBy(DB::raw('1'))->get()->map(fn (stdClass $baris): array => (array) $baris)->all(), $tabel);
}

/** Arsip yang index-nya dihitung dengan kunci yang sedang terpasang. */
function arsipUjiKunci(string $nik, array $ubah = []): int
{
    return ArsipBerekening::create(['nik' => $nik, ...$ubah])->id;
}

beforeEach(function () {
    // Di cache milik tes, supaya tidak meninggalkan berkas penanda di storage/.
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->maintenanceMode()->activate([]);
});

it('membuat pencarian menemukan semua data, dan hanya mengubah index', function () {
    $karyawan = [Employee::factory()->withNpwp(15)->create(), Employee::factory()->foreigner()->create(), Employee::factory()->create(['bpjs_health_number' => null])];
    DB::table('employees')->update(['updated_at' => '2020-01-01 00:00:00+00']);
    $index = array_flip(array_map(fn (string $kolom): string => "{$kolom}_index", Alat::KOLOM_KARYAWAN));
    $lain = fn (): array => array_map(fn (array $baris): array => array_diff_key($baris, $index), isiTabelUjiKunci('employees')[0]);
    [$semula, $audits] = [$lain(), DB::table('audits')->count()];
    config(['pii.index_key' => Alat::kunci()]);
    expect(Employee::whereEncrypted('nik', $karyawan[0]->nik)->exists())->toBeFalse();

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:hitung-ulang-index');

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('employees.nik: 2 dihitung ulang, 0 sudah cocok, 0 tidak terbuka, 0 salah format, 0 ditolak database, 0 bernomor sama',
            'employees.bpjs_health_number: 2 dihitung ulang', 'employees.bpjs_employment_number: 3 dihitung ulang',
            'employees.passport_number: 1 dihitung ulang', 'employees.residence_permit_number: 1 dihitung ulang',
            'employees.npwp_number: 1 dihitung ulang')
        ->and($lain())->toBe($semula)
        ->and(DB::table('audits')->count())->toBe($audits);

    foreach ($karyawan as $satu) {
        foreach (array_filter(Alat::KOLOM_KARYAWAN, fn (string $kolom): bool => $satu->{$kolom} !== null) as $kolom) {
            expect(Employee::whereEncrypted($kolom, $satu->{$kolom})->pluck('id')->all())->toBe([$satu->id]);
        }
    }

    // NPWP 15 digit juga ditemukan lewat bentuk 16 digitnya.
    expect(Employee::whereEncrypted('npwp_number', '0'.$karyawan[0]->npwp_number)->pluck('id')->all())->toBe([$karyawan[0]->id])
        ->and(Alat::jalankan('data-pribadi:periksa')[0])->toBe(0);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:hitung-ulang-index');
    expect($kode)->toBe(0)->and($keluaran)->toContain('employees.nik: 0 dihitung ulang, 2 sudah cocok', 'buat ulang cache config');
});

it('menolak berjalan di luar mode pemeliharaan', function () {
    Alat::karyawan(1);
    $semula = isiTabelUjiKunci('employees');
    config(['pii.index_key' => Alat::kunci()]);
    app()->maintenanceMode()->deactivate();

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:hitung-ulang-index');

    expect($kode)->toBe(1)->and($keluaran)->toContain('harus dalam mode pemeliharaan')->and(isiTabelUjiKunci('employees'))->toBe($semula);
});

it('membatalkan semua tabel dan menyebut barisnya bila ada yang gagal', function () {
    Alat::pakaiTabelFiktif();
    $sah = arsipUjiKunci('9971064506900041', ['rekening' => '9900112233']);
    $asing = arsipUjiKunci('9971064506900042', ['deleted_at' => now()]);
    $pendek = arsipUjiKunci('9971064506900043', ['rahasia' => true]);
    DB::table('uji_kunci_arsip')->where('id', $asing)->update(['nik' => Alat::denganKunci(['key' => Alat::kunci()], fn (): string => new PiiCipher()->encrypt('9971064506900042'))]);
    DB::table('uji_kunci_arsip')->where('id', $pendek)->update(['nik' => new PiiCipher()->encrypt('9971')]);
    foreach (['S-1', 'S-2', 'S-3'] as $kode) {
        Setoran::create(['kode' => $kode, 'rekening' => '9900112244']);
    }
    DB::statement("alter table uji_kunci_setoran add constraint uji_kunci_setoran_tolak check (kode <> 'S-2') not valid");
    Alat::abaikanPerubahan('uji_kunci_setoran', "old.kode = 'S-3'");
    $semula = isiTabelUjiKunci('uji_kunci_arsip', 'uji_kunci_setoran');
    config(['pii.index_key' => Alat::kunci()]);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:hitung-ulang-index');

    expect($kode)->toBe(1)->and($sah)->toBeInt()
        ->and($keluaran)->toContain("Id yang tidak terbuka di uji_kunci_arsip.nik: {$asing}\n", "Id yang salah format di uji_kunci_arsip.nik: {$pendek}\n",
            "Id yang ditolak database di uji_kunci_setoran.rekening: S-2, S-3\n", 'uji_kunci_setoran.rekening: 1 dihitung ulang', 'tidak ada satu index pun yang berubah')
        ->and(isiTabelUjiKunci('uji_kunci_arsip', 'uji_kunci_setoran'))->toBe($semula);
});

it('tidak menganggap index yang tertukar sebagai nomor ganda', function () {
    Alat::pakaiTabelFiktif();
    $id = array_map(arsipUjiKunci(...), ['9971064506900051', '9971064506900052', '9971064506900053']);
    config(['pii.index_key' => Alat::kunci()]);
    $index = fn (string $nik): string => new PiiCipher()->blindIndex('nik', $nik);
    // Tiap baris memegang index milik baris sebelumnya, jadi tidak ada urutan yang bebas bentrok, dan dua baris harus
    // menunggu bersamaan.
    foreach (['9971064506900053', '9971064506900051', '9971064506900052'] as $urutan => $nik) {
        DB::table('uji_kunci_arsip')->where('id', $id[$urutan])->update(['nik_index' => $index($nik)]);
    }

    expect(Alat::jalankan('data-pribadi:hitung-ulang-index')[0])->toBe(0)
        ->and(DB::table('uji_kunci_arsip')->orderBy('id')->pluck('nik_index')->all())
        ->toBe([$index('9971064506900051'), $index('9971064506900052'), $index('9971064506900053')]);
});

it('menyebut kedua baris yang nomornya memang sama, lalu membatalkan semuanya', function () {
    Alat::pakaiTabelFiktif();
    arsipUjiKunci('9971064506900061');
    $pertama = arsipUjiKunci('9971064506900062', ['rekening' => '9900112233']);
    // Tersimpan ganda oleh proses yang memakai kunci index lain. Rekeningnya boleh sama, karena tidak unik.
    $kedua = Alat::denganKunci(['index_key' => Alat::kunci()], fn (): int => arsipUjiKunci('9971064506900062', ['rekening' => '9900112233']));
    $semula = isiTabelUjiKunci('uji_kunci_arsip');
    config(['pii.index_key' => Alat::kunci()]);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:hitung-ulang-index');

    expect($kode)->toBe(1)
        ->and($keluaran)->toContain('uji_kunci_arsip.nik: 2 dihitung ulang', "Id yang bernomor sama di uji_kunci_arsip.nik: {$pertama}, {$kedua}\n")
        ->not->toContain('Id yang bernomor sama di uji_kunci_arsip.rekening')
        ->and(isiTabelUjiKunci('uji_kunci_arsip'))->toBe($semula);
});

it('menahan penulisan proses lain di semua tabel sejak sebelum membaca', function () {
    Alat::pakaiTabelFiktif();
    arsipUjiKunci('9971064506900071');
    config(['pii.index_key' => Alat::kunci()]);
    $terkunci = [];
    Alat::sela('select "id"', 1, function () use (&$terkunci): void {
        $terkunci = DB::table('pg_locks')->join('pg_class', 'pg_class.oid', 'pg_locks.relation')->whereRaw("pid = pg_backend_pid() and granted and relkind = 'r'")
            ->where('mode', 'ShareRowExclusiveLock')->orderBy('relname')->pluck('relname')->unique()->values()->all();
    });

    expect(Alat::jalankan('data-pribadi:hitung-ulang-index')[0])->toBe(0)->and($terkunci)->toBe(['uji_kunci_arsip', 'uji_kunci_setoran']);
});

it('tidak mengubah satu index pun bila terputus di tengah', function (Closure $putuskan, string $galat) {
    // Keluar dari transaksi tes, supaya yang diuji transaksi milik perintahnya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    Alat::karyawan(501);
    $semula = isiTabelUjiKunci('employees');
    config(['pii.index_key' => Alat::kunci()]);
    $putuskan();

    expect(fn () => Artisan::call('data-pribadi:hitung-ulang-index'))->toThrow($galat)
        ->and(DB::transactionLevel())->toBe(0)
        ->and(isiTabelUjiKunci('employees') === $semula)->toBeTrue();
})->with([
    'galat' => [fn () => Alat::sela('update', 400, fn () => throw new LogicException('terputus')), LogicException::class],
    'koneksi putus' => [fn () => Alat::putuskanSebelum('update', 400), CleanedPdoException::class],
]);
