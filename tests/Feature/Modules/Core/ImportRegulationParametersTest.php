<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Actions\ImportRegulationParameters;
use App\Modules\Core\Actions\RegulationImportResult;
use App\Modules\Core\Exceptions\InvalidRegulationFile;
use App\Modules\Core\Exceptions\RegulationImportFailed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const FILE_REGULASI_FIKTIF = __DIR__.'/../../../Fixtures/regulasi-fiktif/parameter_regulasi.json';

function imporRegulasi(string $jalur = FILE_REGULASI_FIKTIF): RegulationImportResult
{
    return app(ImportRegulationParameters::class)->handle($jalur);
}

/** @return list<array<string, mixed>> */
function barisFiktif(): array
{
    return json_decode((string) file_get_contents(FILE_REGULASI_FIKTIF), true)['parameter'];
}

/** @return list<array<string, mixed>> Isi tabel apa adanya, termasuk id dan waktu impor. */
function isiTabelRegulasi(): array
{
    return DB::table('regulation_parameters')->orderBy('id')->get()->map(fn (stdClass $baris): array => (array) $baris)->all();
}

beforeEach(function () {
    $this->jalur = (string) tempnam(sys_get_temp_dir(), 'regulasi-fiktif-');
    $this->tulis = fn (array $baris) => file_put_contents(
        $this->jalur,
        json_encode(['skema' => 1, 'jumlah' => count($baris), 'parameter' => $baris], JSON_THROW_ON_ERROR),
    );
});

afterEach(fn () => unlink($this->jalur));

describe('tabel', function () {
    it('memakai tipe kolom yang diminta, dengan numeric tanpa presisi', function () {
        $kolom = array_map(
            fn (array $kolom): string => $kolom['type'].($kolom['nullable'] ? ' null' : ''),
            array_column(Schema::getColumns('regulation_parameters'), null, 'name'),
        );

        expect($kolom)->toBe([
            'id' => 'bigint', 'kode' => 'text', 'parameter' => 'text null', 'kategori' => 'text null',
            'nilai' => 'numeric', 'satuan' => 'text',
            'batas_bawah' => 'numeric null', 'batas_atas' => 'numeric null', 'satuan_batas' => 'text null',
            'berlaku_sejak' => 'date', 'berlaku_sampai' => 'date null', 'dasar_hukum' => 'text', 'sumber' => 'text null',
            'diverifikasi_oleh' => 'jsonb', 'tanggal_verifikasi' => 'date',
            'diimpor_pada' => 'timestamp(0) with time zone', 'hash_file' => 'text',
        ]);
    });

    it('menolak baris yang melanggar batasan', function (array $ganti, ?string $sqlstate) {
        imporRegulasi();
        $baris = [...isiTabelRegulasi()[0], 'id' => 0, 'kode' => 'contoh.lain', ...$ganti];

        try {
            DB::table('regulation_parameters')->insert($baris);
            $hasil = null;
        } catch (QueryException $galat) {
            $hasil = $galat->getCode();
        }

        expect($hasil)->toBe($sqlstate);
    })->with([
        'kode dan tanggal kembar' => [['kode' => 'contoh.lapis'], '23505'],
        'berakhir sebelum mulai' => [['berlaku_sampai' => '2026-12-31'], '23514'],
        'batas terbalik' => [['batas_bawah' => '2', 'batas_atas' => '1.99'], '23514'],
        'tepat di batas diterima' => [['berlaku_sampai' => '2027-01-01', 'batas_bawah' => '2', 'batas_atas' => '2.0'], null],
    ]);
});

describe('impor yang berhasil', function () {
    it('mengisi tabel persis seperti isi file dan mengembalikan ringkasan', function () {
        $this->travelTo('2027-01-15 08:30:00');

        $hasil = imporRegulasi();
        $hash = hash_file('sha256', FILE_REGULASI_FIKTIF);
        $isi = array_map(fn (array $baris): array => [
            ...array_diff_key($baris, ['id' => true]),
            'diverifikasi_oleh' => json_decode($baris['diverifikasi_oleh'], true),
        ], isiTabelRegulasi());

        expect($hasil)->toEqual(new RegulationImportResult(rows: 3, codes: 2, hash: $hash))
            ->and($isi)->toEqual(array_map(
                fn (array $baris): array => [...$baris, 'diimpor_pada' => '2027-01-15 08:30:00+00', 'hash_file' => $hash],
                barisFiktif(),
            ))
            // toEqual() membandingkan teks angka sebagai float, jadi angkanya diperiksa lagi sebagai teks.
            ->and(array_column($isi, 'nilai'))->toBe(['0.1234567890123456789', '2.5', '-3']);
    });

    it('menghasilkan isi yang sama saat diulang, selain id dan waktu impor', function () {
        $berubah = ['id' => true, 'diimpor_pada' => true];

        $this->travelTo('2027-01-15 08:30:00');
        imporRegulasi();
        $lama = isiTabelRegulasi();

        $this->travelTo('2027-01-16 08:30:00');
        imporRegulasi();

        foreach (isiTabelRegulasi() as $urutan => $baris) {
            expect(array_diff_key($baris, $berubah))->toBe(array_diff_key($lama[$urutan], $berubah))
                ->and($baris['id'])->toBeGreaterThan(max(array_column($lama, 'id')))
                ->and($baris['diimpor_pada'])->toBe('2027-01-16 08:30:00+00');
        }

        expect(DB::table('regulation_parameters')->count())->toBe(3);
    });

    it('mengganti seluruh isi, juga bila barisnya melebihi batas parameter satu query', function () {
        imporRegulasi();
        // 16 kolom x 4.100 baris = 65.600, sedangkan PostgreSQL menerima paling banyak 65.535.
        ($this->tulis)(array_map(fn (int $nomor): array => [...barisFiktif()[0], 'kode' => "contoh.{$nomor}"], range(1, 4100)));

        expect(imporRegulasi($this->jalur)->rows)->toBe(4100)
            ->and(DB::table('regulation_parameters')->count())->toBe(4100)
            ->and(DB::table('regulation_parameters')->where('kode', 'contoh.tarif')->exists())->toBeFalse();
    });

    it('mengunci tabel sebelum menghapus isinya', function () {
        DB::enableQueryLog();
        imporRegulasi();
        $perintah = array_map(fn (array $query): string => strtolower(strtok($query['query'], ' ')), DB::getQueryLog());

        // Kunci bertahan sampai transaksi terluar selesai, jadi masih terlihat dari dalam tes.
        $kunci = DB::table('pg_locks')->whereRaw("relation = 'regulation_parameters'::regclass and pid = pg_backend_pid()")->pluck('mode');

        expect($perintah)->toBe(['lock', 'delete', 'insert'])
            ->and($kunci)->toContain('ShareRowExclusiveLock');
    });
});

describe('impor yang gagal', function () {
    it('menolak file sebelum menyentuh database', function (string $isi, string $masalah, ?string $jalur = null) {
        imporRegulasi();
        $lama = isiTabelRegulasi();
        file_put_contents($this->jalur, $isi);
        DB::enableQueryLog();

        expect(fn () => imporRegulasi($jalur ?? $this->jalur))->toThrow(InvalidRegulationFile::class, $masalah)
            ->and(DB::getQueryLog())->toBe([])
            ->and(isiTabelRegulasi())->toBe($lama);
    })->with([
        'file kosong' => ['', 'bukan JSON yang sah'],
        'isi salah' => ['{"skema": 1, "jumlah": 0, "parameter": []}', "'parameter' kosong"],
        'file tidak ada' => ['', 'tidak ada atau tidak bisa dibaca', __DIR__.'/tidak-ada.json'],
        'folder' => ['', 'tidak ada atau tidak bisa dibaca', __DIR__],
    ]);

    it('mengembalikan isi lama bila database gagal setelah DELETE, tanpa isi baris di pesannya', function () {
        imporRegulasi();
        $lama = isiTabelRegulasi();
        ($this->tulis)([[...barisFiktif()[0], 'nilai' => str_repeat('7', 140_000)]]);

        // Dihitung tepat setelah DELETE, untuk membuktikan bahwa isi lama memang sempat hilang.
        $sisa = null;
        DB::listen(function (QueryExecuted $query) use (&$sisa) {
            if (str_starts_with($query->sql, 'delete')) {
                $sisa = DB::table('regulation_parameters')->count();
            }
        });

        try {
            imporRegulasi($this->jalur);
            $this->fail('Seharusnya melempar exception.');
        } catch (RegulationImportFailed $galat) {
            expect((string) $galat)->toContain('22003')->not->toContain('7777')->not->toContain('00000000-0000');
        }

        expect($sisa)->toBe(0)
            ->and($lama)->toHaveCount(3)
            ->and(isiTabelRegulasi())->toBe($lama);
    });
});
