<?php

use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Contracts\PositionGradeEntry;
use App\Modules\Organization\Contracts\PositionGrades;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;

/** Golongan satu jabatan pada beberapa tanggal, sebagai urutannya, atau null bila belum punya golongan. */
function urutanGolongan(Position $jabatan, string ...$tanggal): array
{
    return array_map(fn (string $hari): ?int => app(PositionGrades::class)->gradeFor($jabatan->id, new DateTimeImmutable($hari))?->rank, $tanggal);
}

beforeEach(function () {
    [$this->satu, $this->dua, $this->tiga] = array_map(fn (int $urutan) => JobGrade::factory()->create(['rank' => $urutan]), [1, 2, 3]);
    $this->awal = PositionGrade::factory()->for($this->satu)->create();
    $this->jabatan = $this->awal->position;
    $this->ubah = fn (JobGrade $golongan, string $tanggal) => app(SetPositionGrade::class)->handle($this->jabatan, $golongan, new DateTimeImmutable($tanggal));
});

it('membaca golongan sehari sebelum, tepat di hari, dan sehari sesudah perubahan', function () {
    ($this->ubah)($this->dua, '2027-06-01');

    expect(urutanGolongan($this->jabatan, '2026-12-31', '2027-01-01', '2027-01-02'))->toBe([null, 1, 1])
        ->and(urutanGolongan($this->jabatan, '2027-05-31', '2027-06-01', '2027-06-02', '2099-12-31'))->toBe([1, 2, 2, 2])
        ->and(app(PositionGrades::class)->gradeFor($this->jabatan->id, new DateTimeImmutable('2027-07-01')))
        ->toEqual(new PositionGradeEntry($this->dua->id, $this->dua->name, 2, new DateTimeImmutable('2027-06-01 00:00:00 UTC')));
});

it('memberlakukan perubahan mundur hanya sampai perubahan berikutnya', function () {
    ($this->ubah)($this->dua, '2027-12-01');
    ($this->ubah)($this->tiga, '2027-11-01');

    expect(urutanGolongan($this->jabatan, '2027-10-31', '2027-11-01', '2027-11-30', '2027-12-01'))->toBe([1, 3, 3, 2]);
});

it('mengabaikan baris yang dibatalkan dan memakai penggantinya', function () {
    $salah = ($this->ubah)($this->dua, '2027-06-01');
    $salah->forceFill(['voided_at' => now()])->save();
    ($this->ubah)($this->tiga, '2027-07-01');

    expect(urutanGolongan($this->jabatan, '2027-06-01', '2027-06-30', '2027-07-01'))->toBe([1, 1, 3]);
});

it('membaca banyak jabatan dengan satu query, dan membedakan yang belum punya golongan dari yang tidak ada', function () {
    $lain = PositionGrade::factory()->count(5)->for($this->tiga)->create()->pluck('position_id')->all();
    $belum = PositionGrade::factory()->create(['effective_from' => '2027-01-02'])->position_id;
    $layanan = app(PositionGrades::class);
    $tanggal = new DateTimeImmutable('2027-01-01');
    DB::enableQueryLog();

    $hasil = $layanan->gradesFor([$this->jabatan->id, ...$lain, $belum, $belum], $tanggal);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(array_map(fn (?PositionGradeEntry $g): ?int => $g?->rank, $hasil))
        ->toEqual([$this->jabatan->id => 1] + array_fill_keys($lain, 3) + [$belum => null])
        ->and($layanan->gradesFor([], $tanggal))->toBe([])
        ->and(fn () => $layanan->gradesFor([$this->jabatan->id, 0], $tanggal))->toThrow(InvalidArgumentException::class, 'Jabatan tidak ada: 0')
        ->and(fn () => $layanan->gradeFor(0, $tanggal))->toThrow(InvalidArgumentException::class, 'Jabatan tidak ada: 0');
});

it('memakai tanggal yang tertulis di objek, dan menolak tanggal yang membawa jam', function () {
    $layanan = app(PositionGrades::class);
    // Tengah malam 1 Januari WIB masih 31 Desember di UTC.
    $wib = new DateTimeImmutable('2027-01-01', new DateTimeZone('Asia/Jakarta'));

    expect($layanan->gradeFor($this->jabatan->id, $wib)?->rank)->toBe(1)
        ->and(fn () => $layanan->gradeFor($this->jabatan->id, $wib->setTimezone(new DateTimeZone('UTC'))))
        ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam: 2026-12-31 17:00:00');
});
