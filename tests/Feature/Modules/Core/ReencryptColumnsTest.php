<?php

// Semua kunci dan nomor dibuat acak. NIK berkode wilayah 99, yang tidak ada.

use App\Modules\Core\Encryption\CleanedPdoException;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom as Alat;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\ArsipBerekening;
use Tests\Feature\Modules\Core\KolomEnkripsiFiktif\Laporan\Setoran;

/** Enkripsi dengan kunci lama, yang sekarang ada di PII_PREVIOUS_KEYS. */
function sandiLamaUjiKunci(string $nilai): string
{
    return Alat::denganKunci(['key' => config('pii.previous_keys'), 'previous_keys' => ''], fn (): string => new PiiCipher()->encrypt($nilai));
}

function gantiPiiKeyUjiKunci(): void
{
    config(['pii.previous_keys' => config('pii.key'), 'pii.key' => Alat::kunci()]);
}

/** @return array<int, ?string> */
function nikTersimpanUjiKunci(): array
{
    return DB::table('employees')->orderBy('id')->pluck('nik', 'id')->all();
}

it('membuat semua nilai terbaca tanpa kunci lama, tanpa mengubah index, kolom lain, dan audits', function () {
    Employee::factory()->create();
    Employee::factory()->foreigner()->create();
    $nilai = fn (): array => Employee::query()->orderBy('id')->get()->map(fn (Employee $k): array => array_map(fn (string $kolom) => $k->{$kolom}, Alat::KOLOM_KARYAWAN))->all();
    $kolomLain = fn (): array => DB::table('employees')->orderBy('id')->get()->map(fn (stdClass $baris): array => array_diff_key((array) $baris, array_flip(Alat::KOLOM_KARYAWAN)))->all();
    DB::table('employees')->update(['updated_at' => '2020-01-01 00:00:00+00']);
    [$nilaiSemula, $lainSemula, $audits] = [$nilai(), $kolomLain(), DB::table('audits')->count()];
    gantiPiiKeyUjiKunci();
    $terkini = Employee::factory()->create();

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain(
            'employees.nik: 1 dienkripsi ulang, 1 sudah memakai PII_KEY yang sekarang, 0 tidak terbuka, 0 ditolak database',
            'employees.bpjs_health_number: 2 dienkripsi ulang, 1 sudah', 'employees.bpjs_employment_number: 2 dienkripsi ulang, 1 sudah',
            'employees.passport_number: 1 dienkripsi ulang, 0 sudah', 'employees.residence_permit_number: 1 dienkripsi ulang, 0 sudah',
            'Jalankan sekali lagi',
        );

    config(['pii.previous_keys' => '']);
    $terkini->forceDelete();

    expect($nilai())->toBe($nilaiSemula)
        ->and($kolomLain())->toBe($lainSemula)
        ->and(DB::table('audits')->whereNot('event', 'deleted')->count())->toBe($audits + 1)
        ->and(Alat::jalankan('data-pribadi:periksa')[0])->toBe(0);

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');
    expect($kode)->toBe(0)->and($keluaran)->toContain('PII_PREVIOUS_KEYS kosong')->not->toContain('Jalankan sekali lagi');
});

it('memproses setiap tabel, juga baris yang terhapus lunak atau tersaring', function () {
    Alat::pakaiTabelFiktif();
    ArsipBerekening::create(['nik' => '9971064506900011', 'rekening' => '9900112233'])->delete();
    ArsipBerekening::create(['nik' => '9971064506900012', 'rahasia' => true]);
    Setoran::create(['kode' => 'S-1', 'rekening' => '9900112244']);
    gantiPiiKeyUjiKunci();

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');
    config(['pii.previous_keys' => '']);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('uji_kunci_arsip.nik: 2 dienkripsi ulang', 'uji_kunci_arsip.rekening: 1 dienkripsi ulang', 'uji_kunci_setoran.rekening: 1 dienkripsi ulang')
        ->and(Alat::jalankan('data-pribadi:periksa')[0])->toBe(0);
});

it('melanjutkan sisanya setelah terputus, tanpa menulis ulang yang sudah selesai', function () {
    // Lebih dari dua tahap, dengan sisa satu baris di tahap terakhir.
    Alat::karyawan(1_001);
    gantiPiiKeyUjiKunci();
    Alat::sela('update', 601, fn () => throw new LogicException('terputus'));

    // Yang sedang ditulis saat terputus ikut batal, sama seperti prosesnya mati sebelum COMMIT.
    expect(fn () => Artisan::call('data-pribadi:enkripsi-ulang'))->toThrow(LogicException::class, 'terputus');
    $sebagian = nikTersimpanUjiKunci();

    $jumlah = ['select' => 0, 'update' => 0];
    DB::listen(function (QueryExecuted $kueri) use (&$jumlah): void {
        $jumlah['select'] += (int) str_contains($kueri->sql, 'order by "id" asc limit');
        $jumlah['update'] += (int) str_starts_with($kueri->sql, 'update');
    });
    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('employees.nik: 401 dienkripsi ulang, 600 sudah')
        // Satu dari empat select membaca retention_holds, yang kosong.
        ->and($jumlah)->toBe(['select' => 4, 'update' => 401])
        ->and(array_slice(nikTersimpanUjiKunci(), 0, 600))->toBe(array_slice($sebagian, 0, 600));
});

it('tidak menimpa perubahan pengguna selama perintah berjalan', function () {
    [$diubah, $prosesLama, $dihapus, $dikosongkan] = Alat::karyawan(4);
    gantiPiiKeyUjiKunci();
    $nikLama = '9971064506900022';
    // Di antara perintahnya membaca satu tahap dan memproses baris pertamanya.
    Alat::sela('select "id", "nik"', 1, function () use ($diubah, $prosesLama, $dihapus, $dikosongkan, $nikLama) {
        Employee::query()->find($diubah)->forceFill(['nik' => '9971064506900021'])->save();
        // Sebuah worker dengan cache config lama masih menulis dengan kunci lama.
        DB::table('employees')->where('id', $prosesLama)->update(['nik' => sandiLamaUjiKunci($nikLama), 'nik_index' => new PiiCipher()->blindIndex('nik', $nikLama)]);
        DB::table('employees')->delete($dihapus);
        Employee::query()->find($dikosongkan)->forceFill([
            'nik' => null, 'nationality' => 'JP', 'passport_number' => 'FIKTIF1', 'residence_permit_number' => 'FIKTIF2', 'residence_permit_expires_on' => '2030-01-01',
        ])->save();
    });

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');
    config(['pii.previous_keys' => '']);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('employees.nik: 1 dienkripsi ulang, 1 sudah', '0 tidak terbuka, 0 ditolak database')
        ->and(Employee::query()->orderBy('id')->get()->map(fn (Employee $k): ?string => $k->nik)->all())->toBe(['9971064506900021', $nikLama, null]);
});

it('melaporkan nilai yang gagal tanpa menghentikan yang lain, juga bila ditolak database', function () {
    [$rusak, $asing, $ditolak, $diabaikan, $baik] = Alat::karyawan(5);
    DB::table('employees')->where('id', $rusak)->update(['nik' => 'eyJpdiI6rusak']);
    DB::table('employees')->where('id', $asing)->update(['nik' => Alat::denganKunci(['key' => Alat::kunci()], fn (): string => new PiiCipher()->encrypt('9971064506900031'))]);
    // Seperti karyawan yang tercatat sebelum kolom kewarganegaraan ada: CHECK NOT VALID menolak setiap perubahan barisnya.
    DB::statement('alter table employees drop constraint employees_nationality_required_check');
    DB::table('employees')->where('id', $ditolak)->update(['nationality' => null]);
    DB::statement('alter table employees add constraint employees_nationality_required_check check (nationality is not null) not valid');
    Alat::abaikanPerubahan('employees', "old.id = {$diabaikan}");
    $semula = nikTersimpanUjiKunci();
    gantiPiiKeyUjiKunci();

    [$kode, $keluaran] = Alat::jalankan('data-pribadi:enkripsi-ulang');
    $sekarang = nikTersimpanUjiKunci();

    expect($kode)->toBe(1)
        ->and($keluaran)->toContain('employees.nik: 1 dienkripsi ulang, 0 sudah memakai PII_KEY yang sekarang, 2 tidak terbuka, 2 ditolak database',
            "Id yang tidak terbuka di employees.nik: {$rusak}, {$asing}\n", "Id yang ditolak database di employees.nik: {$ditolak}, {$diabaikan}\n",
            'Kunci lama belum boleh dicabut')
        ->and($sekarang[$baik])->not->toBe($semula[$baik])
        ->and(array_diff_key($sekarang, [$baik => 0]))->toBe(array_diff_key($semula, [$baik => 0]));
});

it('berhenti bila koneksi database putus, dan tidak melaporkannya sebagai nilai yang ditolak', function () {
    // Keluar dari transaksi tes, supaya koneksinya boleh diputus. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    Alat::karyawan(3);
    $semula = nikTersimpanUjiKunci();
    gantiPiiKeyUjiKunci();
    Alat::putuskanSebelum('update', 2);

    expect(fn () => Artisan::call('data-pribadi:enkripsi-ulang'))->toThrow(CleanedPdoException::class, 'server closed the connection')
        ->and(array_diff_assoc(nikTersimpanUjiKunci(), $semula))->toHaveCount(1);
});
