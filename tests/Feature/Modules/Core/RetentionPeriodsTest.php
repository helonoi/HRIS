<?php

use App\Modules\Core\Exceptions\RetentionPeriodMissing;
use App\Modules\Core\Models\RetentionPeriod;
use App\Modules\Core\Services\RetentionDates;
use App\Modules\Core\Services\RetentionPeriods;
use Illuminate\Support\Facades\DB;

function isiMasaSimpan(int $bulan, string $berlaku = '2027-01-01', string $jenis = 'uji.satu'): RetentionPeriod
{
    return RetentionPeriod::factory()->create(['data_type' => $jenis, 'months' => $bulan, 'effective_from' => $berlaku]);
}

function batasSimpan(string $jenis = 'uji.satu'): string
{
    return app(RetentionPeriods::class)->endsOn($jenis, new DateTimeImmutable('2027-01-15'))->format('Y-m-d');
}

beforeEach(fn () => $this->travelTo('2027-06-01 05:00:00'));

it('gagal dengan menyebut jenis datanya bila masa simpannya belum diisi atau belum berlaku', function () {
    isiMasaSimpan(1, jenis: 'uji.dua');
    isiMasaSimpan(1, '2027-06-02');
    $pesan = 'Masa simpan untuk jenis data uji.satu belum diisi atau belum berlaku.';

    expect(fn () => batasSimpan())->toThrow(RetentionPeriodMissing::class, $pesan)
        ->and(fn () => app(RetentionPeriods::class)->isExpired('uji.satu', new DateTimeImmutable('2027-01-15')))
        ->toThrow(RetentionPeriodMissing::class, $pesan);
});

it('memakai pengaturan baru mulai tanggal berlakunya di WIB, dan pengaturan lama tetap tersimpan', function () {
    $lama = isiMasaSimpan(2);
    isiMasaSimpan(3, '2027-07-01');

    // 23:59:59 dan 00:00:00 WIB. Di UTC keduanya masih 30 Juni.
    $this->travelTo('2027-06-30 16:59:59');
    expect(batasSimpan())->toBe('2027-03-15');
    $this->travelTo('2027-06-30 17:00:00');
    expect(batasSimpan())->toBe('2027-04-15')
        ->and($lama->refresh()->months)->toBe(2);
});

it('memakai yang terakhir dicatat pada tanggal berlaku yang sama, bukan pada tanggal yang lebih lama', function () {
    isiMasaSimpan(3, '2027-06-01');
    isiMasaSimpan(2, '2027-06-01');
    isiMasaSimpan(1, '2027-05-31');
    isiMasaSimpan(4, '2027-06-01', 'uji.dua');

    expect(batasSimpan())->toBe('2027-03-15')
        ->and(batasSimpan('uji.dua'))->toBe('2027-05-15');
});

it('menyatakan data habis masa simpannya sehari setelah batas', function () {
    isiMasaSimpan(3);
    $habis = fn (string $hari): bool => app(RetentionPeriods::class)->isExpired('uji.satu', new DateTimeImmutable($hari));

    expect([$habis('2027-03-02'), $habis('2027-03-01'), $habis('2027-02-28')])->toBe([false, false, true]);
});

it('menghitung batas yang sama dengan PostgreSQL, untuk setiap tanggal di tahun biasa dan tahun kabisat', function () {
    $baris = DB::select("SELECT awal::date::text AS awal, bulan, (awal::date + make_interval(months => bulan))::date::text AS batas
        FROM generate_series(timestamp '2027-01-01', '2028-12-31', '1 day') awal, generate_series(1, 13) bulan");
    $beda = array_filter($baris, fn (stdClass $b): bool => RetentionDates::endsOn(new DateTimeImmutable($b->awal), $b->bulan)->format('Y-m-d') !== $b->batas);

    expect($baris)->toHaveCount(731 * 13)->and($beda)->toBe([]);
});
