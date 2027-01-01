<?php

// Semua nomor perkara, orang, dan kode jenis data di sini karangan.

use App\Models\User;
use App\Modules\Core\Encryption\PiiCipher;
use App\Modules\Core\Enums\HoldReason;
use App\Modules\Core\Models\RetentionHold;
use App\Modules\Organization\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom as Alat;

const NOMOR_PENAHANAN = '9900731/Pdt.Uji-PHI/2099/PN Fiktif Jkt.Pst';

/** SQLSTATE yang menolak perintah ini beserta nama constraint-nya bila ada, atau null bila diterima. */
function tolakPenahanan(Closure $perintah): ?string
{
    try {
        DB::transaction(fn () => $perintah());
    } catch (QueryException $galat) {
        preg_match('/constraint "(\w+)"/', $galat->getMessage(), $nama);

        return trim($galat->getCode().' '.($nama[1] ?? ''));
    }

    return null;
}

/** @param array<string, mixed> $isi */
function ubahPenahanan(RetentionHold $penahanan, array $isi): ?string
{
    return tolakPenahanan(fn () => DB::table('retention_holds')->where('id', $penahanan->id)->update($isi));
}

/** @return array{case_number: string, case_number_index: string} Isi kolom yang sah untuk nomor lain. */
function nomorLainPenahanan(): array
{
    return ['case_number' => new PiiCipher()->encrypt('9900999/Uji/2099'), 'case_number_index' => new PiiCipher()->blindIndex('case_number', '9900999 UJI 2099')];
}

/** Penahanan dengan nomor perkara: satu aktif dan satu sudah dilepas. @return list<RetentionHold> */
function penahananBernomor(): array
{
    return [
        RetentionHold::factory()->withCaseNumber(NOMOR_PENAHANAN)->create(),
        RetentionHold::factory()->withCaseNumber(NOMOR_PENAHANAN)->released()->create(),
    ];
}

it('menolak isi yang salah di database', function (Closure $isi, ?string $galat) {
    $sah = array_diff_key(RetentionHold::factory()->withCaseNumber()->released()->create()->getAttributes(), ['id' => true]);

    expect(tolakPenahanan(fn () => DB::table('retention_holds')->insert([...$sah, ...$isi($sah)])))->toBe($galat);
})->with([
    'pembanding yang sah' => [fn () => [], null],
    'tanpa nomor perkara' => [fn () => ['case_number' => null, 'case_number_index' => null], null],
    'dilepas di detik yang sama' => [fn (array $sah) => ['released_at' => $sah['created_at']], null],
    'satu jenis data' => [fn () => ['data_type' => 'uji.fiktif'], null],
    'karyawan tidak ada' => [fn () => ['employee_id' => 999999], '23503 retention_holds_employee_id_foreign'],
    'jenis data teks kosong' => [fn () => ['data_type' => ''], '23514 retention_holds_data_type_check'],
    'alasan di luar pilihan' => [fn () => ['reason' => 'lainnya'], '23514 retention_holds_reason_check'],
    'alasan dari labelnya' => [fn () => ['reason' => 'Perkara di pengadilan'], '23514 retention_holds_reason_check'],
    'nomor perkara polos' => [fn () => ['case_number' => NOMOR_PENAHANAN], '23514 retention_holds_case_number_cipher_check'],
    'index polos' => [fn () => ['case_number_index' => NOMOR_PENAHANAN], '23514 retention_holds_case_number_index_check'],
    'nomor tanpa index' => [fn () => ['case_number_index' => null], '23514 retention_holds_case_number_pair_check'],
    'index tanpa nomor' => [fn () => ['case_number' => null], '23514 retention_holds_case_number_pair_check'],
    'pemasang nol' => [fn () => ['placer_id' => 0], '23514 retention_holds_placer_id_check'],
    // Kode wilayah 99 tidak ada, jadi NIK ini tidak bisa milik orang sungguhan.
    'pemasang sepanjang NIK' => [fn () => ['placer_id' => 9971010101010001], '23514 retention_holds_placer_id_check'],
    'pelepas nol' => [fn () => ['releaser_id' => 0], '23514 retention_holds_releaser_id_check'],
    'pelepas sepanjang NIK' => [fn () => ['releaser_id' => 9971010101010001], '23514 retention_holds_releaser_id_check'],
    'pelepas tanpa waktu' => [fn () => ['released_at' => null], '23514 retention_holds_release_pair_check'],
    'waktu tanpa pelepas' => [fn () => ['releaser_id' => null], '23514 retention_holds_release_pair_check'],
    'dilepas sebelum dipasang' => [fn () => ['released_at' => '2020-01-01 00:00:00+00'], '23514 retention_holds_released_at_check'],
]);

it('menerima keempat alasan, dan tidak ada yang lain', function () {
    foreach (HoldReason::cases() as $alasan) {
        RetentionHold::factory()->create(['reason' => $alasan]);
    }

    expect(RetentionHold::query()->orderBy('id')->get()->map(fn (RetentionHold $satu): string => $satu->reason->label())->all())->toBe([
        'Perselisihan hubungan industrial', 'Perkara di pengadilan', 'Pemeriksaan instansi pemerintah', 'Permintaan karyawan untuk kepentingan hukumnya',
    ])->and(array_column(HoldReason::cases(), 'value'))->toBe(['industrial_dispute', 'court_case', 'government_inspection', 'employee_request']);
});

it('menolak perubahan setiap kolom lain, sendirian maupun bersama perubahan yang boleh', function (Closure $buat) {
    $penahanan = $buat();
    // Nilainya sah, supaya yang menolak pasti triggernya.
    $lain = [
        'id' => 999999, 'employee_id' => Employee::factory()->create()->id, 'data_type' => 'uji.lain', 'reason' => 'court_case',
        'placer_id' => 999999, 'created_at' => '2020-01-01 00:00:00+00',
    ];
    $pelepasan = ['released_at' => now()->addDay(), 'releaser_id' => 999998];

    // Semua kolom, supaya kolom baru yang lupa dijaga membuat tes ini gagal.
    expect([...array_keys($lain), ...array_keys($pelepasan), ...array_keys(nomorLainPenahanan())])
        ->toEqualCanonicalizing(Schema::getColumnListing('retention_holds'));

    foreach ($lain as $kolom => $nilai) {
        expect($penahanan->fresh()->getRawOriginal($kolom))->not->toBe($nilai, $kolom)
            ->and(ubahPenahanan($penahanan, [$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and(ubahPenahanan($penahanan, [$kolom => $nilai, ...$pelepasan]))->toBe('P0001', "{$kolom} dan pelepasan")
            ->and(ubahPenahanan($penahanan, [$kolom => $nilai, ...nomorLainPenahanan()]))->toBe('P0001', "{$kolom} dan nomor perkara");
    }

    foreach ($pelepasan as $kolom => $nilai) {
        expect(ubahPenahanan($penahanan, [$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and(ubahPenahanan($penahanan, [$kolom => $nilai, ...nomorLainPenahanan()]))->toBe('P0001', "{$kolom} dan nomor perkara");
    }

    // Nomornya juga tidak bisa ikut berubah saat dilepas, satu kolom maupun keduanya.
    foreach ([nomorLainPenahanan(), array_slice(nomorLainPenahanan(), 0, 1), array_slice(nomorLainPenahanan(), 1)] as $nomor) {
        expect(ubahPenahanan($penahanan, [...$pelepasan, ...$nomor]))->toBe('P0001');
    }
})->with([
    'aktif' => [fn () => RetentionHold::factory()->create()],
    'aktif bernomor' => [fn () => RetentionHold::factory()->withCaseNumber()->create()],
    'dilepas' => [fn () => RetentionHold::factory()->released()->create()],
    'dilepas bernomor' => [fn () => RetentionHold::factory()->withCaseNumber()->released()->create()],
]);

it('hanya bisa dilepas satu kali, dan pelepas pertamanya tetap', function (Closure $buat) {
    $penahanan = $buat();
    $lepas = fn (int $pelepas): ?string => ubahPenahanan($penahanan, ['released_at' => now()->addMinutes($pelepas), 'releaser_id' => $pelepas]);

    // Tanggal lepas yang mundur ditolak juga di sini, bukan hanya saat ditambah.
    expect(ubahPenahanan($penahanan, ['released_at' => '2020-01-01 00:00:00+00', 'releaser_id' => 7]))->toBe('23514 retention_holds_released_at_check')
        ->and($lepas(7))->toBeNull();
    $semula = $penahanan->fresh()->getAttributes();

    expect($semula['releaser_id'])->toBe(7)
        ->and($lepas(8))->toBe('P0001')
        ->and(ubahPenahanan($penahanan, ['released_at' => null, 'releaser_id' => null]))->toBe('P0001')
        ->and($penahanan->fresh()->getAttributes())->toBe($semula);
})->with([
    'tanpa nomor' => [fn () => RetentionHold::factory()->create()],
    'bernomor' => [fn () => RetentionHold::factory()->withCaseNumber()->create()],
]);

it('tidak menerima nomor perkara yang diisi belakangan atau dikosongkan', function () {
    $kosong = ['case_number' => null, 'case_number_index' => null];

    foreach ([RetentionHold::factory()->create(), RetentionHold::factory()->released()->create()] as $tanpaNomor) {
        expect(ubahPenahanan($tanpaNomor, nomorLainPenahanan()))->toBe('P0001')
            // Perintah yang tidak mengubah apa pun juga ditolak.
            ->and(ubahPenahanan($tanpaNomor, $kosong))->toBe('P0001');
    }

    foreach (penahananBernomor() as $bernomor) {
        expect(ubahPenahanan($bernomor, $kosong))->toBe('P0001')
            ->and(ubahPenahanan($bernomor, [...$kosong, 'released_at' => now()->addDay(), 'releaser_id' => 7]))->toBe('P0001')
            ->and(ubahPenahanan($bernomor, ['case_number' => null]))->toBe('P0001')
            ->and(ubahPenahanan($bernomor, ['case_number_index' => null]))->toBe('P0001');
    }
});

it('menolak penghapusan, juga bila tidak ada baris yang kena', function (string $perintah) {
    $penahanan = RetentionHold::factory()->create();
    RetentionHold::factory()->released()->create();
    // Tabel ini punya penjaga TRUNCATE sendiri, yang bisa menolak lebih dulu.
    DB::statement('ALTER TABLE employee_assignments DISABLE TRIGGER USER');

    expect(tolakPenahanan(fn () => DB::statement($perintah)))->toBe('P0001')
        ->and(tolakPenahanan(fn () => $penahanan->delete()))->toBe('P0001')
        ->and(DB::table('retention_holds')->count())->toBe(2);
})->with([
    'DELETE FROM retention_holds', 'DELETE FROM retention_holds WHERE released_at IS NOT NULL', 'DELETE FROM retention_holds WHERE false',
    'TRUNCATE retention_holds', 'TRUNCATE employees CASCADE',
]);

it('tetap terbaca dan ditemukan setelah kuncinya diganti, aktif maupun sudah dilepas', function (array $kunciLama, string $perintah, string $laporan, string $kolom) {
    // Di cache milik tes, supaya tidak meninggalkan berkas penanda di storage/. Hanya perintah index yang membutuhkannya.
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->maintenanceMode()->activate([]);
    $penahanan = penahananBernomor();
    RetentionHold::factory()->create();
    $isi = fn (): array => DB::table('retention_holds')->orderBy('id')->get()->map(fn (stdClass $baris): array => (array) $baris)->all();
    $semula = $isi();
    config([...array_map(fn (string $asal): mixed => config($asal), $kunciLama), "pii.{$kolom}" => Alat::kunci()]);

    [$kode, $keluaran] = Alat::jalankan($perintah);
    config(['pii.previous_keys' => '']);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain("retention_holds.case_number: 2 {$laporan}", '0 ditolak database')
        ->not->toContain('1 ditolak database', '2 ditolak database', NOMOR_PENAHANAN)
        ->and(Alat::jalankan('data-pribadi:periksa')[0])->toBe(0)
        ->and(RetentionHold::whereEncrypted('case_number', NOMOR_PENAHANAN)->orderBy('id')->pluck('id')->all())->toBe(array_column($penahanan, 'id'));

    // Hanya kolom yang kuncinya diganti yang berubah, dan hanya di baris yang bernomor.
    $ditulis = $kolom === 'key' ? 'case_number' : 'case_number_index';
    foreach ($isi() as $urutan => $baris) {
        expect(array_keys(array_diff_assoc($baris, $semula[$urutan])))->toBe($urutan < 2 ? [$ditulis] : []);
    }
    foreach ($penahanan as $satu) {
        expect($satu->fresh()->case_number)->toBe(NOMOR_PENAHANAN);
    }
})->with([
    'PII_KEY' => [['pii.previous_keys' => 'pii.key'], 'data-pribadi:enkripsi-ulang', 'dienkripsi ulang', 'key'],
    'PII_INDEX_KEY' => [[], 'data-pribadi:hitung-ulang-index', 'dihitung ulang', 'index_key'],
]);

it('menyimpan nomor perkara terenkripsi, menampilkannya seperti aslinya, dan menemukannya', function () {
    $penahanan = RetentionHold::factory()->withCaseNumber(NOMOR_PENAHANAN)->create();
    RetentionHold::factory()->withCaseNumber()->create();
    $baris = DB::table('retention_holds')->find($penahanan->id);
    $tampak = json_encode([$penahanan->fresh()->toArray(), $penahanan->toArray()], JSON_UNESCAPED_SLASHES).$penahanan->fresh()->toJson(JSON_UNESCAPED_SLASHES);

    expect($baris->case_number)->toStartWith('eyJpdiI6')
        ->and($penahanan->fresh()->case_number)->toBe(NOMOR_PENAHANAN)
        ->and($tampak)->toContain('"employee_id"')->not->toContain('case_number', '9900731', $baris->case_number, $baris->case_number_index);

    foreach ([NOMOR_PENAHANAN, '9900731 pdt uji phi 2099 pn fiktif jkt pst', '9900731/PDT.UJI–PHI/2099/PN. FIKTIF JKT PST'] as $ketikan) {
        expect(RetentionHold::whereEncrypted('case_number', $ketikan)->pluck('id')->all())->toBe([$penahanan->id], $ketikan);
    }

    expect(RetentionHold::whereEncrypted('case_number', '990073/1Pdt.Uji-PHI/2099/PN Fiktif Jkt.Pst')->exists())->toBeFalse();
});

it('mencatat pemasangan dan pelepasan tanpa nomor perkaranya', function () {
    $penahanan = RetentionHold::factory()->withCaseNumber(NOMOR_PENAHANAN)->create(['data_type' => 'uji.fiktif']);
    $pelepas = User::factory()->create()->id;
    $penahanan->forceFill(['released_at' => '2099-02-03 04:05:06', 'releaser_id' => $pelepas])->save();

    $baris = DB::table('audits')->where('auditable_type', RetentionHold::class)->orderBy('id')->get();
    $nilai = $baris->map(fn (stdClass $satu): array => [$satu->event, json_decode($satu->old_values, true), json_decode($satu->new_values, true)])->all();
    // Semua kolom dari semua baris. Garis miring terbalik dibuang, karena JSON menulis / sebagai \/.
    $teks = str_replace('\\', '', DB::table('audits')->get()->map(fn (stdClass $satu): string => implode(' ', (array) $satu))->implode("\n"));
    $tersimpan = DB::table('retention_holds')->find($penahanan->id);

    expect($nilai)->toEqual([
        ['created', [], [
            'employee_id' => $penahanan->employee_id, 'data_type' => 'uji.fiktif', 'reason' => 'industrial_dispute', 'placer_id' => $penahanan->placer_id,
            'case_number' => '[BERUBAH]', 'case_number_index' => '[BERUBAH]',
        ]],
        ['updated', ['released_at' => null, 'releaser_id' => null], ['released_at' => '2099-02-03 04:05:06', 'releaser_id' => $pelepas]],
    ])->and($teks)->toContain('industrial_dispute')->not->toContain('9900731', $tersimpan->case_number, $tersimpan->case_number_index)
        ->and(strtolower($teks))->not->toContain('pn fiktif');
});

it('mencatat nomor perkara yang kosong sama seperti yang terisi', function () {
    RetentionHold::factory()->create();

    expect(DB::table('audits')->where('auditable_type', RetentionHold::class)->value('new_values'))->toContain('"case_number": "[BERUBAH]"');
});

it('menolak nomor perkara diganti lewat model, juga tanpa event', function (?string $lama, ?string $baru, Closure $simpan) {
    $penahanan = RetentionHold::factory()->withCaseNumber($lama)->create();
    $semula = DB::table('retention_holds')->find($penahanan->id);

    expect(fn () => $simpan($penahanan->fresh(), $baru))->toThrow(function (LogicException $galat) {
        expect($galat->getMessage())->toContain('Nomor perkara tidak bisa diubah')->not->toContain('99');
    })->and(DB::table('retention_holds')->find($penahanan->id))->toEqual($semula);
})->with([
    'diganti' => [NOMOR_PENAHANAN, '9900999/Uji/2099'],
    'diisi' => [null, '9900999/Uji/2099'],
    'dikosongkan' => [NOMOR_PENAHANAN, null],
])->with([
    'save' => [fn (RetentionHold $satu, ?string $baru) => $satu->forceFill(['case_number' => $baru])->save()],
    'saveQuietly' => [fn (RetentionHold $satu, ?string $baru) => $satu->forceFill(['case_number' => $baru])->saveQuietly()],
    'bersama pelepasan' => [fn (RetentionHold $satu, ?string $baru) => $satu->forceFill(['case_number' => $baru, 'released_at' => now(), 'releaser_id' => 7])->save()],
    // Tidak lewat save(). Ditambah nol, jadi bagi trigger hanya nomornya yang berubah.
    'increment' => [fn (RetentionHold $satu, ?string $baru) => $satu->forceFill([])->increment('placer_id', 0, ['case_number' => $baru])],
]);

it('tetap bisa dilepas lewat model bila nomornya diisi ulang dengan nomor yang sama', function () {
    $penahanan = penahananBernomor()[0]->fresh();
    $penahanan->forceFill(['case_number' => NOMOR_PENAHANAN, 'released_at' => now(), 'releaser_id' => 7])->save();

    expect($penahanan->fresh()->releaser_id)->toBe(7)->and($penahanan->fresh()->case_number)->toBe(NOMOR_PENAHANAN);
});

it('menolak semua aksi lewat policy, dengan method biasa', function (string $aksi) {
    $pengguna = User::factory()->create();

    expect(method_exists(Gate::getPolicyFor(RetentionHold::class), $aksi))->toBeTrue()
        ->and(method_exists(Gate::getPolicyFor(RetentionHold::class), 'before'))->toBeFalse()
        ->and(Gate::forUser($pengguna)->allows($aksi, RetentionHold::class))->toBeFalse()
        ->and(Gate::forUser($pengguna)->allows($aksi, new RetentionHold))->toBeFalse();
})->with(['viewAny', 'view', 'create', 'update', 'delete']);

it('naik lagi setelah turun, tanpa sisa trigger dan fungsi', function () {
    $migrasi = require database_path('migrations/2027_01_02_000000_create_retention_holds_table.php');
    $sisa = fn (): array => [
        Schema::hasTable('retention_holds'),
        DB::table('pg_trigger')->where('tgname', 'like', 'retention\_holds\_%')->count(),
        DB::table('pg_proc')->where('proname', 'like', 'retention\_holds\_%')->count(),
    ];

    expect($sisa())->toBe([true, 2, 2]);
    $migrasi->down();
    expect($sisa())->toBe([false, 0, 0]);
    $migrasi->up();
    expect($sisa())->toBe([true, 2, 2]);
});
