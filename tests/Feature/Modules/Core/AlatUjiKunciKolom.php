<?php

namespace Tests\Feature\Modules\Core;

use App\Modules\Core\Encryption\EncryptedModels;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Organization\Models\Employee;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Alat bantu bersama untuk tes perintah data-pribadi. Semua kunci dan nomor dibuat di sini. */
final class AlatUjiKunciKolom
{
    public const array KOLOM_KARYAWAN = ['nik', 'bpjs_health_number', 'bpjs_employment_number', 'passport_number', 'residence_permit_number', 'npwp_number'];

    public static function kunci(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    /** Menjalankan $aksi dengan sebagian kunci diganti, lalu mengembalikannya. */
    public static function denganKunci(array $kunci, Closure $aksi): mixed
    {
        $semula = config('pii');
        config(['pii' => [...$semula, ...$kunci]]);

        try {
            return $aksi();
        } finally {
            config(['pii' => $semula]);
        }
    }

    /** Dua tabel fiktif, yang modelnya menggantikan semua model di app/. */
    public static function pakaiTabelFiktif(): void
    {
        DB::statement('create table uji_kunci_arsip (id bigserial primary key, nik text, nik_index text unique,
            rekening text, rekening_index text, rahasia boolean not null default false, deleted_at timestamptz)');
        DB::statement('create table uji_kunci_setoran (kode text primary key, rekening text, rekening_index text)');
        app()->instance(EncryptedModels::class, new EncryptedModels(__DIR__.'/KolomEnkripsiFiktif', __NAMESPACE__.'\KolomEnkripsiFiktif'));
    }

    /**
     * Karyawan fiktif yang ditulis sekaligus, karena jumlahnya bisa ratusan. Hanya kolom yang wajib.
     *
     * @return list<int>
     */
    public static function karyawan(int $jumlah): array
    {
        $sebelum = (int) DB::table('employees')->max('id');
        DB::table('employees')->insert(array_map(fn (): array => Employee::factory()
            ->make(['bpjs_health_number' => null, 'bpjs_employment_number' => null])->getAttributes(), range(1, $jumlah)));

        return DB::table('employees')->where('id', '>', $sebelum)->orderBy('id')->pluck('id')->all();
    }

    /** @return list<string> Setiap isi kolom terenkripsi dan index-nya, beserta nilai polosnya bila terbuka. */
    private static function rahasia(): array
    {
        $rahasia = array_map(fn (string $kunci): string => substr($kunci, 7), array_values(config('pii')));

        foreach (['employees', 'retention_holds', 'uji_kunci_arsip', 'uji_kunci_setoran'] as $tabel) {
            foreach (DB::getSchemaBuilder()->hasTable($tabel) ? DB::table($tabel)->get() : [] as $baris) {
                foreach ((array) $baris as $kolom => $isi) {
                    if ($isi !== null && isset($baris->{"{$kolom}_index"})) {
                        array_push($rahasia, $isi, $baris->{"{$kolom}_index"});
                        $rahasia[] = rescue(fn (): string => new PiiCipher()->decrypt($isi), $isi, false);
                    }
                }
            }
        }

        return array_filter($rahasia);
    }

    /** @return array{int, string} Kode keluar dan keluarannya, yang sudah dipastikan tidak memuat kunci atau nilai. */
    public static function jalankan(string $perintah): array
    {
        $rahasia = self::rahasia();
        $log = tempnam(sys_get_temp_dir(), 'uji-kunci-kolom');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
        $kode = Artisan::call($perintah);
        $keluaran = Artisan::output();
        $terbaca = $keluaran.file_get_contents($log);
        unlink($log);

        expect(array_filter([...$rahasia, ...self::rahasia()], fn (string $satu): bool => str_contains($terbaca, $satu)))->toBe([]);

        return [$kode, $keluaran];
    }

    /** Menjalankan $aksi tepat setelah kueri ke-$urutan yang diawali $awalan. */
    public static function sela(string $awalan, int $urutan, Closure $aksi): void
    {
        $ke = 0;
        DB::listen(function (QueryExecuted $kueri) use ($awalan, $urutan, $aksi, &$ke): void {
            if (str_starts_with($kueri->sql, $awalan) && ++$ke === $urutan) {
                $aksi();
            }
        });
    }

    /** Trigger yang membatalkan perubahan baris tertentu tanpa galat. Hilang bersama transaksi tes. */
    public static function abaikanPerubahan(string $tabel, string $syarat): void
    {
        DB::statement("create function uji_kunci_abaikan() returns trigger language plpgsql as 'begin return null; end'");
        DB::statement("create trigger uji_kunci_abaikan before update on {$tabel} for each row when ({$syarat}) execute function uji_kunci_abaikan()");
    }

    /** Memutus koneksi database lewat koneksi lain, tepat sebelum kueri ke-$urutan yang diawali $awalan. */
    public static function putuskanSebelum(string $awalan, int $urutan): void
    {
        config(['database.connections.pemutus' => config('database.connections.pgsql')]);
        $proses = DB::scalar('select pg_backend_pid()');
        $ke = 0;
        DB::connection()->beforeExecuting(function (string $sql) use ($awalan, $urutan, $proses, &$ke): void {
            if (str_starts_with($sql, $awalan) && ++$ke === $urutan) {
                DB::connection('pemutus')->select('select pg_terminate_backend(?, 5000)', [$proses]);
                DB::purge('pemutus');
            }
        });
    }
}
