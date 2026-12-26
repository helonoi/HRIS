<?php

namespace Tests\Feature\Modules\Organization;

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\NameCleaner;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use stdClass;

/** Alat bantu bersama untuk tes modul Organization. */
final class AlatUjiOrganisasi
{
    /** Cara menulis `Uji Satu` yang harus dianggap nama yang sama. */
    public const array NAMA_KEMBAR = [
        'sama persis' => 'Uji Satu',
        'huruf berbeda' => 'uJI sATU',
        'spasi di awal dan akhir' => '  Uji Satu ',
        'tab dan baris baru' => "\tUJI SATU\r\n",
        'spasi tak-putus' => "\u{00A0}Uji Satu\u{00A0}",
        'spasi ganda di tengah' => 'Uji  Satu',
        'tab di tengah' => "Uji\tSatu",
        'baris baru di tengah' => "Uji\r\nSatu",
        'spasi tak-putus di tengah' => "Uji\u{00A0}Satu",
        'spasi campuran di tengah' => "UJI \u{00A0}\t\n sATU",
    ];

    public const array NAMA_KOSONG = [
        'kosong' => '', 'spasi' => '   ', 'tab dan baris baru' => "\t\r\n", 'spasi tak-putus' => "\u{00A0}", 'tanpa lebar' => "\u{200B}",
    ];

    /** @return array<string, string> Identitas WNI yang lengkap untuk SaveEmployee, dengan NIK fiktif berawalan 99. */
    public static function wni(): array
    {
        return ['nationality' => 'ID', 'nik' => fake()->unique()->numerify('99##############')];
    }

    /**
     * Baris karyawan yang lengkap untuk ditulis lewat SQL. Nomornya sudah terenkripsi, tidak seperti di raw().
     *
     * @param  array<string, mixed>  $isi
     * @return array<string, mixed>
     */
    public static function barisKaryawan(array $isi = []): array
    {
        return Employee::factory()->make($isi)->getAttributes();
    }

    /** Nama constraint yang menolak perintah SQL ini, atau null bila diterima. */
    public static function penolak(Closure $perintah): ?string
    {
        try {
            // Savepoint, supaya query sesudah penolakan tetap bisa berjalan di transaksi tes.
            DB::transaction(fn () => $perintah());
        } catch (QueryException $galat) {
            return preg_match('/constraint "(\w+)"/', $galat->getMessage(), $cocok) === 1 ? $cocok[1] : $galat->getMessage();
        }

        return null;
    }

    /**
     * Karakter yang diubah NameCleaner tetapi diterima CHECK, atau sebaliknya, beserta letaknya di dalam nama.
     *
     * @param  array<string, mixed>  $baris
     * @return list<string>
     */
    public static function bedaDenganCheck(string $tabel, array $baris, string $constraint, string $kolom = 'name'): array
    {
        $tulis = fn (string $nama) => self::penolak(fn () => DB::table($tabel)->insert([...$baris, $kolom => $nama]));
        [$beda, $diperiksa] = [[], 0];

        // Semua karakter Unicode yang mungkin tidak terlihat. NUL tidak bisa disimpan PostgreSQL.
        for ($kode = 1; $kode <= 0x10FFFF; $kode++) {
            // mb_chr() mengembalikan false untuk surrogate, yang bukan karakter.
            $karakter = (string) mb_chr($kode);

            if (preg_match('/^[\s\p{Z}\p{Cc}\p{Cf}'.Str::INVISIBLE_CHARACTERS.']$/Du', $karakter) !== 1) {
                continue;
            }

            $diperiksa++;

            foreach (['awal' => "{$karakter}Uji", 'tengah' => "Uji{$karakter}Satu", 'akhir' => "Uji{$karakter}"] as $letak => $nama) {
                if ($tulis($nama) !== (NameCleaner::clean($nama) === $nama ? null : $constraint)) {
                    $beda[] = sprintf('U+%04X di %s', $kode, $letak);
                }
            }
        }

        // Tanpa ini, pola yang rusak membuat semuanya terlewat dan terlihat lulus.
        expect($diperiksa)->toBeGreaterThan(200);

        return $beda;
    }

    /** @return list<array{string, array<string, mixed>, array<string, mixed>}> kejadian, nilai lama, nilai baru */
    public static function riwayat(Model $model): array
    {
        return DB::table('audits')->where(['auditable_type' => $model::class, 'auditable_id' => $model->getKey()])->orderBy('id')->get()
            ->map(fn (stdClass $a): array => [$a->event, json_decode($a->old_values, true), json_decode($a->new_values, true)])->all();
    }

    /**
     * Yang salah di policy sebuah model: tidak terpasang, method kurang, memakai before(), atau mengizinkan aksi.
     *
     * @param  class-string<Model>  $model
     * @return list<string>
     */
    public static function masalahPolicy(string $model): array
    {
        $policy = Gate::getPolicyFor($model);

        if ($policy === null) {
            return ['tidak terpasang'];
        }

        $gate = Gate::forUser(User::factory()->create());
        $wajib = ['viewAny', 'view', 'create', 'update', 'delete'];

        return [
            ...(method_exists($policy, 'before') ? ['memakai before()'] : []),
            ...array_values(array_filter($wajib, fn (string $aksi): bool => ! method_exists($policy, $aksi))),
            ...array_values(array_filter([...$wajib, 'restore', 'forceDelete', 'aksiLain'],
                fn (string $aksi): bool => $gate->allows($aksi, $model) || $gate->allows($aksi, new $model))),
        ];
    }
}
