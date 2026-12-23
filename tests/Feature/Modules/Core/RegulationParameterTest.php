<?php

// Semua kode, angka, dan peraturan di file ini fiktif, bukan nilai regulasi.

use App\Modules\Core\Actions\ImportRegulationParameters;
use App\Modules\Core\Contracts\RegulationParameter;
use App\Modules\Core\Contracts\RegulationParameterEntry;
use App\Modules\Core\Contracts\RegulationParameterNotFound;
use App\Modules\Core\Services\DatabaseRegulationParameter;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

const FIXTURE_LAYANAN_REGULASI = __DIR__.'/../../../Fixtures/regulasi-fiktif/parameter_regulasi.json';

/** Mengganti isi tabel lewat Action impor. Tiap argumen menimpa kolom baris `contoh.tarif` pertama di fixture. */
function imporBarisLayanan(array ...$ganti): void
{
    $dasar = json_decode((string) file_get_contents(FIXTURE_LAYANAN_REGULASI), true)['parameter'][1];
    $baris = array_map(fn (array $kolom): array => [...$dasar, ...$kolom], $ganti);
    $jalur = (string) tempnam(sys_get_temp_dir(), 'layanan-regulasi-');

    try {
        file_put_contents($jalur, json_encode(['skema' => 1, 'jumlah' => count($baris), 'parameter' => $baris], JSON_THROW_ON_ERROR));
        app(ImportRegulationParameters::class)->handle($jalur);
    } finally {
        unlink($jalur);
    }
}

/** Sebagai teks, karena toEqual() membandingkan teks angka sebagai float. */
function nilaiRegulasi(string $kode, string|DateTimeInterface $tanggal): string
{
    return (string) app(RegulationParameter::class)->valueFor($kode, is_string($tanggal) ? new DateTimeImmutable($tanggal) : $tanggal);
}

beforeEach(function () {
    app(ImportRegulationParameters::class)->handle(FIXTURE_LAYANAN_REGULASI);
    $this->zonaBawaan = date_default_timezone_get();
});

afterEach(fn () => date_default_timezone_set($this->zonaBawaan));

it('diterima lewat constructor tanpa pendaftaran di provider', function () {
    expect(app()->bound(RegulationParameter::class))->toBeFalse();

    $pemakai = new class(app(RegulationParameter::class))
    {
        public function __construct(public RegulationParameter $parameter) {}
    };

    expect(app($pemakai::class)->parameter)->toBeInstanceOf(DatabaseRegulationParameter::class);
});

it('memilih nilai yang berlaku pada tanggalnya', function (string $tanggal, string $nilai) {
    expect(nilaiRegulasi('contoh.tarif', $tanggal))->toBe($nilai);
})->with([
    'hari pertama masa pertama' => ['2027-01-01', '2.5'],
    'tengah masa pertama' => ['2027-06-15', '2.5'],
    'hari terakhir masa pertama' => ['2027-12-31', '2.5'],
    'hari pertama masa kedua' => ['2028-01-01', '-3'],
    'masa tanpa akhir' => ['2099-12-31', '-3'],
]);

it('menolak tanggal di luar masa berlaku, termasuk celah di antara dua masa', function (string $tanggal, ?string $nilai) {
    imporBarisLayanan(
        ['nilai' => '1', 'berlaku_sejak' => '2027-01-01', 'berlaku_sampai' => '2027-01-31'],
        ['nilai' => '2', 'berlaku_sejak' => '2027-03-01', 'berlaku_sampai' => '2027-03-01'],
        // Kode lain yang selalu berlaku tidak boleh ikut terpilih.
        ['kode' => 'contoh.lain', 'nilai' => '9', 'berlaku_sejak' => '2000-01-01', 'berlaku_sampai' => null],
    );

    $nilai === null
        ? expect(fn () => nilaiRegulasi('contoh.tarif', $tanggal))->toThrow(RegulationParameterNotFound::class, $tanggal)
        : expect(nilaiRegulasi('contoh.tarif', $tanggal))->toBe($nilai);
})->with([
    'sehari sebelum masa pertama' => ['2026-12-31', null],
    'hari terakhir masa pertama' => ['2027-01-31', '1'],
    'sehari sesudah masa pertama' => ['2027-02-01', null],
    'masa yang hanya sehari' => ['2027-03-01', '2'],
    'sehari sesudah masa terakhir' => ['2027-03-02', null],
]);

it('menyebut kode dan tanggal bila kodenya tidak ada', function (string $method) {
    expect(fn () => app(RegulationParameter::class)->{$method}('contoh.tidak_ada', new DateTimeImmutable('2027-01-01')))
        ->toThrow(fn (RegulationParameterNotFound $galat) => expect($galat->getMessage())
            ->toBe('Parameter regulasi "contoh.tidak_ada" tidak ada atau tidak berlaku pada 2027-01-01.'));
})->with(['valueFor', 'entryFor']);

it('mencocokkan kode persis, juga untuk teks yang tidak bisa diterima PostgreSQL', function (string $kode, string $tertulis) {
    expect(fn () => nilaiRegulasi($kode, '2027-01-01'))
        ->toThrow(fn (RegulationParameterNotFound $galat) => expect($galat->getMessage())->toContain($tertulis))
        // Transaksi pemanggil masih bisa dipakai. Setelah query yang gagal, PostgreSQL menolak semua perintah.
        ->and(nilaiRegulasi('contoh.tarif', '2027-01-01'))->toBe('2.5');
})->with([
    'kosong' => ['', '""'],
    'huruf besar' => ['CONTOH.TARIF', '"CONTOH.TARIF"'],
    'spasi di akhir' => ['contoh.tarif ', '"contoh.tarif "'],
    'karakter tak terlihat' => ["contoh.tarif\u{200B}", '"contoh.tarif\u200b"'],
    'NUL di tengah' => ["contoh.tarif\0x", '"contoh.tarif\u0000x"'],
    'UTF-8 rusak' => ["contoh.tarif\xFF", '"contoh.tarif\ufffd"'],
]);

it('memakai tanggal yang tertulis di objek, tanpa konversi zona waktu', function (DateTimeInterface $tanggal, string $nilai) {
    expect(date_default_timezone_get())->toBe('UTC')
        ->and(nilaiRegulasi('contoh.tarif', $tanggal))->toBe($nilai);
})->with([
    // Di UTC masih 31 Desember 2027.
    'WIB' => [new DateTimeImmutable('2028-01-01', new DateTimeZone('Asia/Jakarta')), '-3'],
    'WIT, DateTime' => [new DateTime('2028-01-01', new DateTimeZone('Asia/Jayapura')), '-3'],
    'WIB, Carbon' => [CarbonImmutable::parse('2028-01-01', 'Asia/Jakarta'), '-3'],
    // Di WIB sudah 1 Januari 2028.
    'zona di belakang UTC' => [new DateTimeImmutable('2027-12-31 00:00:00 -11:00'), '2.5'],
]);

it('menolak tanggal yang membawa jam sebelum menyentuh database', function (string $method, string $tanggal) {
    DB::enableQueryLog();

    expect(fn () => app(RegulationParameter::class)->{$method}('contoh.tarif', new DateTimeImmutable($tanggal)))
        ->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam')
        ->and(DB::getQueryLog())->toBe([]);
})->with(['valueFor', 'entryFor'])->with([
    '2027-01-01 07:00:00 Asia/Jakarta', // Tepat tengah malam di UTC.
    '2027-01-01 23:59:59',
    '2027-01-01 00:00:01',
    '2027-01-01 00:00:00.000001',
]);

it('mengembalikan semua kolom', function (string $kode, array $kolom) {
    $entri = app(RegulationParameter::class)->entryFor($kode, new DateTimeImmutable('2027-06-15'));

    $isi = array_map(fn (mixed $nilai): mixed => match (true) {
        $nilai instanceof BigDecimal => "angka {$nilai}",
        $nilai instanceof DateTimeImmutable => $nilai->format('Y-m-d H:i:s.u'),
        default => $nilai,
    }, get_object_vars($entri));

    expect($entri)->toBeInstanceOf(RegulationParameterEntry::class)->and($isi)->toBe($kolom);
})->with([
    'batas terisi' => ['contoh.lapis', [
        'code' => 'contoh.lapis', 'name' => null, 'category' => null,
        'value' => 'angka 0.1234567890123456789', 'unit' => '%',
        'lowerBound' => 'angka 0', 'upperBound' => 'angka 1000.50', 'boundUnit' => 'Rp',
        'legalBasis' => 'Peraturan Contoh 2/2027, Pasal "1"', 'source' => null,
        'effectiveFrom' => '2027-01-01 00:00:00.000000', 'effectiveUntil' => null,
        'verifiedAt' => '2027-01-05 00:00:00.000000',
    ]],
    'batas null' => ['contoh.tarif', [
        'code' => 'contoh.tarif', 'name' => 'Contoh tarif (fiktif)', 'category' => 'Contoh',
        'value' => 'angka 2.5', 'unit' => '%',
        'lowerBound' => null, 'upperBound' => null, 'boundUnit' => null,
        'legalBasis' => 'Peraturan Contoh 1/2027', 'source' => 'https://example.com/peraturan',
        'effectiveFrom' => '2027-01-01 00:00:00.000000', 'effectiveUntil' => '2027-12-31 00:00:00.000000',
        'verifiedAt' => '2027-01-05 00:00:00.000000',
    ]],
]);

it('mengembalikan tanggal yang bisa langsung dipakai lagi, apa pun zona waktu bawaan PHP', function (string $zona) {
    // Jam 00:00 tidak ada pada 4 November 2018 di Sao Paulo, karena jamnya dimajukan.
    imporBarisLayanan(['berlaku_sejak' => '2018-11-04', 'berlaku_sampai' => '2018-11-04', 'tanggal_verifikasi' => '2018-11-04']);
    date_default_timezone_set($zona);

    $layanan = app(RegulationParameter::class);
    $entri = $layanan->entryFor('contoh.tarif', new DateTimeImmutable('2018-11-04 UTC'));

    foreach ([$entri->effectiveFrom, $entri->effectiveUntil, $entri->verifiedAt] as $tanggal) {
        expect($tanggal->format('Y-m-d H:i:s'))->toBe('2018-11-04 00:00:00')
            ->and($layanan->entryFor('contoh.tarif', $tanggal))->toEqual($entri);
    }
})->with(['UTC', 'Asia/Jakarta', 'America/Sao_Paulo']);

it('mengembalikan angka panjang utuh', function (string $nilai) {
    imporBarisLayanan(['nilai' => $nilai, 'batas_bawah' => $nilai, 'batas_atas' => $nilai]);
    $entri = app(RegulationParameter::class)->entryFor('contoh.tarif', new DateTimeImmutable('2027-01-01'));

    expect(nilaiRegulasi('contoh.tarif', '2027-01-01'))->toBe($nilai)
        ->and([(string) $entri->value, (string) $entri->lowerBound, (string) $entri->upperBound])->toBe([$nilai, $nilai, $nilai]);
})->with(['0.1234567890123456789', '-98765432109876543210.0000000000000000001', '4.00']);

it('langsung mengembalikan nilai baru setelah impor ulang', function () {
    $layanan = app(RegulationParameter::class);
    $tanggal = new DateTimeImmutable('2027-01-01');
    $lama = (string) $layanan->valueFor('contoh.tarif', $tanggal);

    imporBarisLayanan(['nilai' => '7.25']);

    expect([$lama, (string) $layanan->valueFor('contoh.tarif', $tanggal)])->toBe(['2.5', '7.25']);
});

it('gagal bila lebih dari satu baris cocok, tanpa memilih salah satu', function (string $method) {
    // Impor menolak masa yang bertumpuk, jadi barisnya ditulis langsung.
    $baris = (array) DB::table('regulation_parameters')->where('kode', 'contoh.tarif')->orderBy('berlaku_sejak')->first();
    DB::table('regulation_parameters')->insert([...array_diff_key($baris, ['id' => true]), 'berlaku_sejak' => '2027-12-31']);

    expect(fn () => app(RegulationParameter::class)->{$method}('contoh.tarif', new DateTimeImmutable('2027-12-31')))
        ->toThrow(UnexpectedValueException::class, 'Lebih dari satu baris parameter regulasi "contoh.tarif" berlaku pada 2027-12-31.')
        ->and(nilaiRegulasi('contoh.tarif', '2027-12-30'))->toBe('2.5');
})->with(['valueFor', 'entryFor']);
