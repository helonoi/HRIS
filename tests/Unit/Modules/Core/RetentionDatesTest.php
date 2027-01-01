<?php

use App\Modules\Core\Services\RetentionDates;
use Carbon\CarbonImmutable;

afterEach(fn () => CarbonImmutable::setTestNow());

it('menghitung batas akhir dari awal masa simpan, juga di akhir bulan', function (string $awal, int $bulan, string $batas) {
    expect(RetentionDates::endsOn(new DateTimeImmutable($awal), $bulan)->format('Y-m-d H:i:s e'))->toBe("{$batas} 00:00:00 UTC");
})->with([
    'tanggal yang sama' => ['2027-01-15', 3, '2027-04-15'],
    '31 Agustus ke Februari' => ['2026-08-31', 6, '2027-02-28'],
    '31 Agustus ke Februari kabisat' => ['2027-08-31', 6, '2028-02-29'],
    '31 ke bulan 30 hari' => ['2027-03-31', 1, '2027-04-30'],
    // Mundur dari 31 Agustus akan memberi 28 Februari, jadi hitungan mundur tidak setara.
    'akhir Februari tetap tanggal 28' => ['2027-02-28', 6, '2027-08-28'],
]);

it('belum habis sampai akhir hari batasnya di WIB, dan habis sehari sesudahnya', function (string $sekarang, bool $habis) {
    CarbonImmutable::setTestNow(new CarbonImmutable($sekarang, 'UTC'));

    expect(RetentionDates::isExpired(new DateTimeImmutable('2027-01-15'), 3))->toBe($habis);
})->with([
    'sehari sebelum batas' => ['2027-04-14 05:00:00', false],
    'tepat di batas' => ['2027-04-15 05:00:00', false],
    'detik terakhir di batas, WIB' => ['2027-04-15 16:59:59', false],
    'sehari sesudah di WIB, masih hari batas di UTC' => ['2027-04-15 17:00:00', true],
    'sehari sesudah' => ['2027-04-16 05:00:00', true],
]);

it('memberi tanggal hari ini di WIB sebagai tengah malam UTC', function () {
    CarbonImmutable::setTestNow(new CarbonImmutable('2027-04-15 17:00:00', 'UTC'));

    expect(RetentionDates::today()->format('Y-m-d H:i:s e'))->toBe('2027-04-16 00:00:00 UTC');
});

it('memakai tanggal yang tertulis di objek, dan menolak tanggal yang membawa jam', function () {
    // Tengah malam 1 Maret WIB masih 28 Februari di UTC.
    $wib = new DateTimeImmutable('2027-03-01', new DateTimeZone('Asia/Jakarta'));

    expect(RetentionDates::endsOn($wib, 1)->format('Y-m-d'))->toBe('2027-04-01')
        ->and(fn () => RetentionDates::endsOn($wib->setTimezone(new DateTimeZone('UTC')), 1))
        ->toThrow(InvalidArgumentException::class, 'Awal masa simpan tidak boleh membawa jam: 2027-02-28 17:00:00');
});

it('menolak lama yang nol atau negatif', function (int $bulan) {
    expect(fn () => RetentionDates::endsOn(new DateTimeImmutable('2027-01-15'), $bulan))->toThrow(InvalidArgumentException::class);
})->with([0, -1]);
