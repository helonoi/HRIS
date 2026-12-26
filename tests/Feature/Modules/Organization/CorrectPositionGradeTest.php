<?php

use App\Modules\Organization\Actions\CorrectPositionGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

it('membatalkan baris yang salah dan menambah penggantinya, juga di tanggal yang sama', function (string $tanggal) {
    $this->travelTo('2027-03-15 08:30:00');
    $salah = PositionGrade::factory()->create();
    $golongan = JobGrade::factory()->create();

    $ganti = app(CorrectPositionGrade::class)->handle($salah, $golongan, new DateTimeImmutable($tanggal));

    expect(DB::table('position_grades')->orderBy('id')->get(['id', 'position_id', 'job_grade_id', 'effective_from', 'voided_at'])->map(fn (stdClass $b) => array_values((array) $b))->all())
        ->toBe([
            [$salah->id, $salah->position_id, $salah->job_grade_id, '2027-01-01', '2027-03-15 08:30:00+00'],
            [$ganti->id, $salah->position_id, $golongan->id, $tanggal, null],
        ])
        ->and(AlatUjiOrganisasi::riwayat($salah)[1])->toEqual(['updated', ['voided_at' => null], ['voided_at' => '2027-03-15 08:30:00']])
        ->and(AlatUjiOrganisasi::riwayat($ganti))->toHaveCount(1);
})->with(['2027-01-01', '2026-12-31']);

it('menolak mengoreksi baris yang sudah dibatalkan, walau model yang diterima masih basi', function () {
    $basi = PositionGrade::factory()->create();
    $koreksi = fn () => app(CorrectPositionGrade::class)->handle($basi, $basi->jobGrade, new DateTimeImmutable('2027-01-01'));
    $koreksi();

    expect($koreksi)->toThrow(GradeRejected::class, 'Golongan ini sudah dikoreksi orang lain.')
        ->and(PositionGrade::query()->count())->toBe(2);
});

it('membiarkan baris lama tetap berlaku bila penggantinya ditolak', function (string $tanggal, string $galat) {
    $lama = PositionGrade::factory()->create();
    PositionGrade::factory()->for($lama->position)->create(['effective_from' => '2027-02-01']);

    expect(fn () => app(CorrectPositionGrade::class)->handle($lama, $lama->jobGrade, new DateTimeImmutable($tanggal)))->toThrow($galat)
        ->and(PositionGrade::query()->whereNull('voided_at')->count())->toBe(2)
        ->and(PositionGrade::query()->count())->toBe(2)
        ->and(AlatUjiOrganisasi::riwayat($lama))->toHaveCount(1);
})->with([['2027-02-01', GradeRejected::class], ['2027-01-01 07:00:00', InvalidArgumentException::class]]);
