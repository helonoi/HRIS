<?php

use App\Models\User;
use App\Modules\Core\Actions\SaveRetentionPeriod;
use App\Modules\Core\Exceptions\RetentionPeriodRejected;
use App\Modules\Core\Models\RetentionPeriod;
use App\Modules\Core\Services\RetentionPeriods;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;

uses(MemakaiModulFiktif::class);

function simpanMasaSimpan(string $jenis = 'uji.catatan', int $bulan = 3, string $berlaku = '2027-07-01', string $dokumen = 'Dokumen Fiktif 1', ?User $pencatat = null): RetentionPeriod
{
    return app(SaveRetentionPeriod::class)->handle($jenis, $bulan, new DateTimeImmutable($berlaku), $dokumen, $pencatat ?? User::factory()->create());
}

/** Pengaturan yang sudah berlaku, supaya angka yang lebih panjang boleh berlaku hari ini. */
function sudahBerlaku(int $bulan): RetentionPeriod
{
    return RetentionPeriod::factory()->create(['data_type' => 'uji.catatan', 'months' => $bulan]);
}

function batasCatatan(): string
{
    return app(RetentionPeriods::class)->endsOn('uji.catatan', new DateTimeImmutable('2027-01-15'))->format('Y-m-d');
}

// Di WIB sudah 1 Juli, di UTC masih 30 Juni.
beforeEach(fn () => $this->travelTo('2027-06-30 17:00:00'));

it('mencatat semua isiannya, dan langsung berlaku hari ini di WIB', function () {
    sudahBerlaku(1);
    $pencatat = User::factory()->create();
    $baru = simpanMasaSimpan(dokumen: " \u{A0}Dokumen Fiktif 1\n", pencatat: $pencatat);

    expect($baru->refresh()->attributesToArray())->toMatchArray([
        'data_type' => 'uji.catatan', 'months' => 3, 'effective_from' => '2027-07-01', 'policy_reference' => 'Dokumen Fiktif 1',
        'recorder_id' => $pencatat->id, 'created_at' => '2027-06-30T17:00:00.000000Z',
    ])->and(RetentionPeriod::query()->count())->toBe(2)
        ->and(batasCatatan())->toBe('2027-04-15');
});

it('menolak isian yang salah tanpa mencatat apa pun', function (array $isian, string $pesan) {
    expect(fn () => simpanMasaSimpan(...$isian))->toThrow(new RetentionPeriodRejected($pesan))
        ->and(RetentionPeriod::query()->count())->toBe(0);
})->with([
    'lama nol' => [['bulan' => 0], 'Masa simpan harus lebih dari nol bulan.'],
    'lama negatif' => [['bulan' => -1], 'Masa simpan harus lebih dari nol bulan.'],
    'kemarin di WIB, hari ini di UTC' => [['berlaku' => '2027-06-30'], 'Tanggal berlaku tidak boleh sebelum hari ini.'],
    'dokumen kosong' => [['dokumen' => ''], 'Rujukan dokumen kebijakan tidak boleh kosong.'],
    'dokumen berisi spasi dan karakter tak terlihat' => [['dokumen' => " \u{A0}\u{200B}\n"], 'Rujukan dokumen kebijakan tidak boleh kosong.'],
    'jenis data tidak terdaftar' => [['jenis' => 'uji.lain'], 'Jenis data uji.lain tidak terdaftar.'],
    'jenis data beda huruf' => [['jenis' => 'Uji.catatan'], 'Jenis data Uji.catatan tidak terdaftar.'],
]);

it('menolak tanggal berlaku yang membawa jam', function () {
    expect(fn () => simpanMasaSimpan(berlaku: '2027-07-01 17:00:00'))
        ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam: 2027-07-01 17:00:00')
        ->and(RetentionPeriod::query()->count())->toBe(0);
});

it('menambah baris untuk perubahan dan perbaikan salah ketik, tanpa mengubah yang lama', function () {
    sudahBerlaku(1);
    simpanMasaSimpan(bulan: 3);
    simpanMasaSimpan(bulan: 30, berlaku: '2027-07-02');
    simpanMasaSimpan(bulan: 5, berlaku: '2027-07-02');

    expect(batasCatatan())->toBe('2027-04-15');
    $this->travelTo('2027-07-01 17:00:00');
    expect(batasCatatan())->toBe('2027-06-15')
        ->and(RetentionPeriod::query()->orderBy('id')->pluck('months')->all())->toBe([1, 3, 30, 5]);
});

it('menunda pengisian pertama dan pemendekan tujuh hari, dihitung di WIB', function (?int $sekarang, int $baru) {
    $sekarang === null ?: sudahBerlaku($sekarang);
    $ditolak = new RetentionPeriodRejected('Masa simpan yang baru diisi atau dipendekkan paling cepat berlaku 8 Juli 2027.');

    expect(fn () => simpanMasaSimpan(bulan: $baru, berlaku: '2027-07-07'))->toThrow($ditolak)
        ->and(simpanMasaSimpan(bulan: $baru, berlaku: '2027-07-08')->months)->toBe($baru);
})->with(['pengisian pertama' => [null, 24], 'pemendekan' => [24, 23]]);

it('tidak menunda angka yang sama atau lebih panjang', function (int $baru) {
    sudahBerlaku(24);

    expect(simpanMasaSimpan(bulan: $baru)->months)->toBe($baru);
})->with([24, 25]);

it('menerima perbaikan salah ketik yang belum berlaku pada tanggal yang sama, selama tidak lebih pendek', function (?int $sekarang) {
    $sekarang === null ?: sudahBerlaku($sekarang);
    simpanMasaSimpan(bulan: 1, berlaku: '2027-07-08');
    $this->travel(5)->days();

    // Sehari lebih awal belum ada yang tercatat selain pengaturan hari ini, jadi tetap menunggu.
    expect(fn () => simpanMasaSimpan(bulan: 12, berlaku: '2027-07-07'))->toThrow(RetentionPeriodRejected::class, '13 Juli 2027')
        ->and(simpanMasaSimpan(bulan: 12, berlaku: '2027-07-08')->months)->toBe(12)
        ->and(fn () => simpanMasaSimpan(bulan: 11, berlaku: '2027-07-08'))->toThrow(RetentionPeriodRejected::class, '13 Juli 2027');
})->with(['pengisian pertama' => [null], 'pemendekan' => [24]]);

it('menerima pembatalan perpanjangan yang belum berlaku', function () {
    sudahBerlaku(24);
    simpanMasaSimpan(bulan: 240, berlaku: '2027-07-02');

    expect(simpanMasaSimpan(bulan: 24, berlaku: '2027-07-02')->months)->toBe(24)
        ->and(fn () => simpanMasaSimpan(bulan: 23, berlaku: '2027-07-02'))->toThrow(RetentionPeriodRejected::class);
});
