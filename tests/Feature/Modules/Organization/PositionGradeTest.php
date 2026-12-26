<?php

use App\Modules\Organization\Actions\CreatePosition;
use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/** SQLSTATE yang menolak perintah ini, atau null. Pemeriksaan yang biasanya menunggu commit ikut dijalankan. */
function sqlstateGolongan(Closure $perintah): ?string
{
    try {
        DB::transaction(function () use ($perintah) {
            $perintah();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
    } catch (QueryException $galat) {
        return (string) $galat->getCode();
    }

    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    return null;
}

it('menyimpan tanggal yang tertulis di zona mana pun, dan mencatatnya di riwayat perubahan', function (string $zona) {
    [$jabatan, $golongan] = [Position::factory()->create(), JobGrade::factory()->create()];
    $riwayat = app(SetPositionGrade::class)->handle($jabatan, $golongan, new DateTimeImmutable('2027-01-01', new DateTimeZone($zona)));
    $isi = ['position_id' => $jabatan->id, 'job_grade_id' => $golongan->id, 'effective_from' => '2027-01-01'];

    expect(array_intersect_key((array) DB::table('position_grades')->sole(), [...$isi, 'voided_at' => null]))->toBe([...$isi, 'voided_at' => null])
        ->and(AlatUjiOrganisasi::riwayat($riwayat))->toEqual([['created', [], $isi]]);
})->with(['UTC', 'Asia/Jayapura', 'America/New_York']);

it('membuat jabatan bersama golongan pertamanya', function () {
    $golongan = JobGrade::factory()->create();
    $jabatan = app(CreatePosition::class)->handle('Jabatan Uji', $golongan, new DateTimeImmutable('2027-01-01'));

    $riwayat = PositionGrade::query()->sole();

    expect([$riwayat->position_id, $riwayat->job_grade_id])->toBe([$jabatan->id, $golongan->id])
        ->and(sqlstateGolongan(fn () => null))->toBeNull();
});

it('tidak meninggalkan jabatan bila golongan pertamanya gagal disimpan', function () {
    expect(fn () => app(CreatePosition::class)->handle('Jabatan Uji', JobGrade::factory()->create(), new DateTimeImmutable('2027-01-01 00:00:01')))
        ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam: 2027-01-01 00:00:01')
        ->and(Position::query()->count())->toBe(0);
});

it('menolak jabatan tanpa golongan di database, juga saat golongannya dibatalkan atau dihapus', function () {
    [$golongan, $lain] = PositionGrade::factory()->count(2)->create();
    $riwayat = DB::table('position_grades')->where('id', $golongan->id);

    expect(sqlstateGolongan(fn () => DB::table('positions')->insert(['name' => 'Uji Satu', 'is_active' => true])))->toBe('23514')
        ->and(sqlstateGolongan(fn () => $riwayat->clone()->update(['voided_at' => now()])))->toBe('23514')
        ->and(sqlstateGolongan(fn () => $riwayat->clone()->delete()))->toBe('23514')
        ->and(DB::table('position_grades')->whereNull('voided_at')->pluck('id')->all())->toEqualCanonicalizing([$golongan->id, $lain->id]);
});

it('menolak satu baris riwayat dihapus, tetapi menerima seluruhnya dihapus bersama jabatannya', function () {
    $jabatan = PositionGrade::factory()->create()->position;
    $lama = PositionGrade::factory()->for($jabatan)->create(['effective_from' => '2026-01-01', 'voided_at' => now()]);

    expect(sqlstateGolongan(fn () => DB::table('position_grades')->delete($lama->id)))->toBe('23514')
        ->and(sqlstateGolongan(function () use ($jabatan) {
            DB::table('position_grades')->where('position_id', $jabatan->id)->delete();
            DB::table('positions')->delete($jabatan->id);
        }))->toBeNull()
        ->and(Position::query()->count())->toBe(0);
});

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

it('melepas syarat golongan saat migrasinya turun, dan memasangnya lagi saat naik', function () {
    $migrasi = require database_path('migrations/2026_12_24_000202_require_grade_for_positions.php');
    $tanpaGolongan = fn (string $nama) => sqlstateGolongan(fn () => DB::table('positions')->insert(['name' => $nama, 'is_active' => true]));

    $migrasi->down();
    expect($tanpaGolongan('Uji Satu'))->toBeNull();

    $migrasi->up();
    expect($tanpaGolongan('Uji Dua'))->toBe('23514');
});
