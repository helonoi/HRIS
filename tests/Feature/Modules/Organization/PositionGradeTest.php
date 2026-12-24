<?php

use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** SQLSTATE yang menolak perintah ini, atau null. */
function sqlstateGolongan(Closure $perintah): ?string
{
    try {
        DB::transaction(fn () => $perintah());
    } catch (QueryException $galat) {
        return (string) $galat->getCode();
    }

    return null;
}

it('menyimpan tanggal yang tertulis di zona mana pun, dan mencatatnya di riwayat perubahan', function (string $zona) {
    [$jabatan, $golongan] = [Position::factory()->create(), JobGrade::factory()->create()];
    $riwayat = app(SetPositionGrade::class)->handle($jabatan, $golongan, new DateTimeImmutable('2027-01-01', new DateTimeZone($zona)));
    $isi = ['position_id' => $jabatan->id, 'job_grade_id' => $golongan->id, 'effective_from' => '2027-01-01'];

    expect(array_intersect_key((array) DB::table('position_grades')->sole(), [...$isi, 'voided_at' => null]))->toBe([...$isi, 'voided_at' => null])
        ->and(AlatUjiOrganisasi::riwayat($riwayat))->toEqual([['created', [], $isi]]);
})->with(['UTC', 'Asia/Jayapura', 'America/New_York']);

it('menolak setiap perubahan pada riwayat golongan selain membatalkannya satu kali', function () {
    $riwayat = PositionGrade::factory()->create();
    PositionGrade::factory()->for($riwayat->position)->create(['effective_from' => '2027-02-01']);
    $ubah = fn (array $isi) => sqlstateGolongan(fn () => DB::table('position_grades')->where('id', $riwayat->id)->update($isi));
    $lain = [
        'id' => 0, 'position_id' => PositionGrade::factory()->create()->position_id, 'job_grade_id' => JobGrade::factory()->create()->id,
        'effective_from' => '2027-01-02', 'created_at' => '2027-01-01 00:00:00+00',
    ];

    // Semua kolom, supaya kolom baru yang lupa dijaga membuat tes ini gagal.
    expect([...array_keys($lain), 'voided_at'])->toEqualCanonicalizing(Schema::getColumnListing('position_grades'));

    foreach ($lain as $kolom => $nilai) {
        expect($ubah([$kolom => $nilai]))->toBe('P0001', $kolom)
            ->and($ubah([$kolom => $nilai, 'voided_at' => now()]))->toBe('P0001', $kolom);
    }

    expect($ubah(['voided_at' => now()]))->toBeNull()
        ->and($ubah(['voided_at' => now()->addDay()]))->toBe('P0001')
        ->and($ubah(['voided_at' => null]))->toBe('P0001');
});

it('menolak dua golongan jabatan yang sama di tanggal yang sama, kecuali yang lama dibatalkan', function () {
    $lama = PositionGrade::factory()->create();
    [$golongan, $tanggal] = [JobGrade::factory()->create(), new DateTimeImmutable('2027-01-01')];
    $isi = ['position_id' => $lama->position_id, 'job_grade_id' => $golongan->id, 'effective_from' => '2027-01-01', 'created_at' => now()];

    expect(fn () => app(SetPositionGrade::class)->handle($lama->position, $golongan, $tanggal))
        ->toThrow(GradeRejected::class, 'Golongan jabatan ini sudah diubah pada tanggal yang sama.')
        ->and(AlatUjiOrganisasi::penolak(fn () => DB::table('position_grades')->insert($isi)))->toBe('position_grades_position_id_effective_from_unique')
        // Tanggal yang sama di jabatan lain, dan tanggal lain di jabatan yang sama.
        ->and(app(SetPositionGrade::class)->handle(PositionGrade::factory()->create(['effective_from' => '2026-01-01'])->position, $golongan, $tanggal)->exists)->toBeTrue()
        ->and(app(SetPositionGrade::class)->handle($lama->position, $golongan, $tanggal->modify('+1 day'))->exists)->toBeTrue();

    $lama->forceFill(['voided_at' => now()])->save();
    expect(app(SetPositionGrade::class)->handle($lama->position, $golongan, $tanggal)->exists)->toBeTrue();
});

it('tidak menyebut galat lain sebagai tanggal ganda', function () {
    $riwayat = PositionGrade::factory()->create();
    PositionGrade::creating(fn (PositionGrade $baru) => $baru->forceFill(['id' => $riwayat->id]));

    expect(fn () => app(SetPositionGrade::class)->handle($riwayat->position, $riwayat->jobGrade, new DateTimeImmutable('2027-02-01')))
        ->toThrow(QueryException::class, 'position_grades_pkey');
});

it('menolak jabatan dan golongan yang punya riwayat dihapus lewat SQL', function (string $tabel, string $kolom) {
    $riwayat = PositionGrade::factory()->create(['voided_at' => now()]);

    expect(AlatUjiOrganisasi::penolak(fn () => DB::table($tabel)->delete($riwayat->getAttribute($kolom))))->toBe("position_grades_{$kolom}_foreign");
})->with([['positions', 'position_id'], ['job_grades', 'job_grade_id']]);

it('menolak semua aksi atas riwayat golongan lewat method policy biasa, tanpa before()', function () {
    expect(AlatUjiOrganisasi::masalahPolicy(PositionGrade::class))->toBe([]);
});

it('membuat lagi tabel riwayat golongan setelah migrasinya turun', function () {
    $migrasi = require database_path('migrations/2026_12_24_000201_create_position_grades_table.php');
    $isi = fn () => [Schema::hasTable('position_grades'), DB::table('pg_proc')->where('proname', 'position_grades_void_only')->exists()];

    $migrasi->down();
    expect($isi())->toBe([false, false]);

    $migrasi->up();
    expect($isi())->toBe([true, true]);
});
