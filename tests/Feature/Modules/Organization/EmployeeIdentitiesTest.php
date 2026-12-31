<?php

use App\Modules\Core\Encryption\PiiDecryptionFailed;
use App\Modules\Organization\Contracts\EmployeeIdentities;
use App\Modules\Organization\Contracts\IdentityPresence;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Core\AlatUjiKunciKolom;

it('menjawab NIK dan NPWP terisi atau tidak, untuk keempat kemungkinannya', function () {
    $karyawan = [
        'keduanya' => [Employee::factory()->withNpwp()->create(), true, true],
        'NIK saja' => [Employee::factory()->create(), true, false],
        'NPWP saja' => [Employee::factory()->foreigner()->withNpwp()->create(), false, true],
        'tidak ada' => [Employee::factory()->foreigner()->create(), false, false],
    ];
    $hasil = app(EmployeeIdentities::class)->presenceOf(array_map(fn (array $isi): int => $isi[0]->id, array_values($karyawan)));

    expect($hasil)->toHaveCount(4);

    foreach ($karyawan as $keadaan => [$orang, $nik, $npwp]) {
        expect($hasil[$orang->id])->toEqual(new IdentityPresence(hasNik: $nik, hasNpwp: $npwp), $keadaan);
    }
});

it('mengikuti nomor yang dikosongkan atau diisi belakangan', function () {
    $orang = Employee::factory()->foreigner()->withNpwp()->create();
    $jawaban = fn (): array => array_map(get_object_vars(...), app(EmployeeIdentities::class)->presenceOf([$orang->id]));

    expect($jawaban())->toBe([$orang->id => ['hasNik' => false, 'hasNpwp' => true]]);

    $orang->forceFill(['nik' => '9971064506900052', 'npwp_number' => null])->save();
    expect($jawaban())->toBe([$orang->id => ['hasNik' => true, 'hasNpwp' => false]]);
});

it('tetap menjawab bila nomornya tidak bisa dibuka', function () {
    $orang = Employee::factory()->withNpwp()->create();
    config(['pii.key' => AlatUjiKunciKolom::kunci()]);

    expect(fn () => $orang->fresh()->nik)->toThrow(PiiDecryptionFailed::class)
        ->and(app(EmployeeIdentities::class)->presenceOf([$orang->id]))->toEqual([$orang->id => new IdentityPresence(hasNik: true, hasNpwp: true)]);
});

it('memakai satu query, dan hanya mengambil id serta jawabannya dari database', function () {
    $orang = Employee::factory()->withNpwp()->count(3)->create();
    DB::enableQueryLog();
    app(EmployeeIdentities::class)->presenceOf($orang->modelKeys());
    $query = DB::getQueryLog();
    DB::disableQueryLog();

    expect($query)->toHaveCount(1);

    // Dijalankan ulang, supaya yang diperiksa benar-benar isi yang keluar dari database, juga yang masih terenkripsi.
    foreach (DB::select($query[0]['query'], $query[0]['bindings']) as $baris) {
        expect((array) $baris)->toBe(['id' => $baris->id, 'has_nik' => true, 'has_npwp' => true])->and($baris->id)->toBeInt();
    }
});

it('menolak karyawan yang tidak ada, dan menerima daftar kosong', function () {
    $orang = Employee::factory()->create();

    expect(fn () => app(EmployeeIdentities::class)->presenceOf([$orang->id, 0, -1]))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0, -1')
        ->and(app(EmployeeIdentities::class)->presenceOf([]))->toBe([]);
});
