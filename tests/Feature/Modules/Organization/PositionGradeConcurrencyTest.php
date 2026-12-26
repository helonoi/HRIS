<?php

use App\Modules\Organization\Actions\CorrectPositionGrade;
use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Dua orang yang menyimpan bersamaan, dengan dua proses PHP dan dua koneksi database sungguhan.
 */

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    // Satu transaksi, karena jabatan tanpa golongan ditolak saat commit.
    $awal = DB::transaction(fn (): PositionGrade => PositionGrade::factory()->create());
    [$this->jabatan, $this->golongan] = [$awal->position, $awal->jobGrade];
});

it('menolak perubahan golongan kedua di tanggal yang sama bila dua orang menyimpan bersamaan', function () {
    $hasil = AlatUjiOrganisasi::bersamaan(
        fn () => app(SetPositionGrade::class)->handle($this->jabatan, $this->golongan, new DateTimeImmutable('2027-02-01')),
        "app(App\Modules\Organization\Actions\SetPositionGrade::class)->handle(App\Modules\Organization\Models\Position::sole(),
            App\Modules\Organization\Models\JobGrade::sole(), new DateTimeImmutable('2027-02-01'));",
    );

    expect($hasil)->toStartWith('GradeRejected 0 Golongan jabatan ini sudah diubah pada tanggal yang sama.')
        ->and(PositionGrade::query()->orderBy('id')->get()->map(fn (PositionGrade $g): string => $g->effective_from->format('Y-m-d'))->all())
        ->toBe(['2027-01-01', '2027-02-01']);
});

it('menyisakan satu golongan bila dua orang masing-masing membatalkan baris yang berbeda lewat SQL', function () {
    app(SetPositionGrade::class)->handle($this->jabatan, $this->golongan, new DateTimeImmutable('2027-02-01'));
    $batalkan = "update position_grades set voided_at = now() where effective_from = '%s'";

    $hasil = AlatUjiOrganisasi::bersamaan(function () use ($batalkan) {
        DB::update(sprintf($batalkan, '2027-01-01'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }, 'DB::update("'.sprintf($batalkan, '2027-02-01').'");');

    expect($hasil)->toContain('23514')->not->toContain('DITERIMA')
        ->and(PositionGrade::query()->whereNull('voided_at')->count())->toBe(1);
});

it('menolak koreksi kedua atas baris yang sama bila dua orang mengoreksi bersamaan', function () {
    $salah = PositionGrade::query()->sole();
    $hasil = AlatUjiOrganisasi::bersamaan(
        fn () => app(CorrectPositionGrade::class)->handle($salah, $this->golongan, new DateTimeImmutable('2027-01-15')),
        "app(App\Modules\Organization\Actions\CorrectPositionGrade::class)->handle(App\Modules\Organization\Models\PositionGrade::sole(),
            App\Modules\Organization\Models\JobGrade::sole(), new DateTimeImmutable('2027-01-20'));",
    );

    expect($hasil)->toStartWith('GradeRejected 0 Golongan ini sudah dikoreksi orang lain.')
        ->and(DB::table('position_grades')->orderBy('id')->pluck('effective_from')->all())->toBe(['2027-01-01', '2027-01-15'])
        ->and(DB::table('position_grades')->whereNull('voided_at')->pluck('effective_from')->all())->toBe(['2027-01-15']);
});
