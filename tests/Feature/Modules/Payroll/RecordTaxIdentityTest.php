<?php

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Actions\CorrectTaxIdentity;
use App\Modules\Payroll\Actions\RecordTaxIdentity;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Exceptions\TaxIdentityRejected;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

beforeEach(fn () => $this->travelTo('2027-03-15 03:00:00'));

function catatIdentitasPajak(Employee $karyawan, TaxIdentityStatus $status, string $berlaku = '2027-01-01', string $diperiksa = '2027-03-10', string $hariIni = '2027-03-15'): TaxIdentityRecord
{
    return app(RecordTaxIdentity::class)->handle($karyawan, $status, new DateTimeImmutable($berlaku), new DateTimeImmutable($diperiksa), User::factory()->create(), new DateTimeImmutable($hariIni));
}

it('menyimpan tanggal berlaku, tanggal periksa, dan pencatatnya, lalu mencatatnya di riwayat perubahan', function (string $zona) {
    [$karyawan, $pencatat] = [Employee::factory()->create(), User::factory()->create()];
    $tanggal = fn (string $hari): DateTimeImmutable => new DateTimeImmutable($hari, new DateTimeZone($zona));
    $catatan = app(RecordTaxIdentity::class)->handle($karyawan, TaxIdentityStatus::RegisteredNik, $tanggal('2027-04-01'), $tanggal('2027-03-10'), $pencatat, $tanggal('2027-03-15'));

    $isi = ['employee_id' => $karyawan->id, 'effective_from' => '2027-04-01', 'status' => 'registered_nik', 'checked_on' => '2027-03-10', 'recorder_id' => $pencatat->id];
    expect((array) DB::table('tax_identity_records')->sole())->toBe(['id' => $catatan->id, ...$isi, 'voided_at' => null, 'created_at' => '2027-03-15 03:00:00+00'])
        ->and(AlatUjiOrganisasi::riwayat($catatan))->toEqual([['created', [], $isi]]);
})->with(['UTC', 'Asia/Jayapura', 'America/New_York']);

it('menerima tanggal periksa sebelum maupun sesudah tanggal berlakunya', function (string $berlaku, string $diperiksa) {
    $catatan = catatIdentitasPajak(Employee::factory()->create(), TaxIdentityStatus::NoValidIdentity, $berlaku, $diperiksa)->fresh();

    expect([$catatan->effective_from->format('Y-m-d'), $catatan->checked_on->format('Y-m-d')])->toBe([$berlaku, $diperiksa]);
})->with([['2027-01-01', '2027-03-10'], ['2027-05-01', '2027-03-10'], ['2027-03-10', '2027-03-10'], ['2025-01-01', '2024-12-31']]);

it('menolak tanggal periksa di masa depan, dengan hari ini menurut WIT', function (string $sekarang, string $hariIni, string $besok) {
    $this->travelTo($sekarang);
    $karyawan = Employee::factory()->create();

    expect(fn () => catatIdentitasPajak($karyawan, TaxIdentityStatus::NoValidIdentity, diperiksa: $besok))
        ->toThrow(TaxIdentityRejected::class, 'Tanggal periksa tidak boleh di masa depan.')
        ->and(TaxIdentityRecord::query()->count())->toBe(0)
        ->and(catatIdentitasPajak($karyawan, TaxIdentityStatus::NoValidIdentity, diperiksa: $hariIni)->exists)->toBeTrue();
})->with([
    'pukul 23.59 WIT' => ['2027-03-14 14:59:59', '2027-03-14', '2027-03-15'],
    'pukul 00.00 WIT' => ['2027-03-14 15:00:00', '2027-03-15', '2027-03-16'],
    'pukul 06.00 WIB' => ['2027-03-14 23:00:00', '2027-03-15', '2027-03-16'],
]);

it('menolak status yang nomornya kosong di data karyawan, dan menerimanya bila terisi', function (TaxIdentityStatus $status, Closure $tanpa, Closure $dengan, string $pesan) {
    expect(fn () => catatIdentitasPajak($tanpa(), $status))->toThrow(TaxIdentityRejected::class, $pesan)
        ->and(TaxIdentityRecord::query()->count())->toBe(0)
        ->and(catatIdentitasPajak($dengan(), $status)->fresh()->status)->toBe($status);
})->with([
    'NIK' => [
        TaxIdentityStatus::RegisteredNik,
        fn () => Employee::factory()->foreigner()->withNpwp()->create(),
        fn () => Employee::factory()->create(),
        'Status ini tidak cocok, karena NIK karyawan ini kosong. Lengkapi NIK-nya, atau pilih status lain.',
    ],
    'NPWP' => [
        TaxIdentityStatus::OwnNpwp,
        fn () => Employee::factory()->create(),
        fn () => Employee::factory()->foreigner()->withNpwp()->create(),
        'Status ini tidak cocok, karena NPWP karyawan ini kosong. Lengkapi NPWP-nya, atau pilih status lain.',
    ],
]);

it('menerima status lama yang nomornya sekarang kosong, hanya bila sudah digantikan catatan lain', function () {
    $wna = Employee::factory()->foreigner()->create(['nik' => '9971064506900058']);
    $catat = fn (string $berlaku, string $hariIni) => catatIdentitasPajak($wna, TaxIdentityStatus::OwnNpwp, $berlaku, hariIni: $hariIni);
    catatIdentitasPajak($wna, TaxIdentityStatus::RegisteredNik, '2027-03-15');

    // Penggantinya baru berlaku besok, atau berlaku sebelum status yang dicatat.
    foreach ([['2027-02-01', '2027-03-14'], ['2027-03-16', '2027-03-20']] as [$berlaku, $hariIni]) {
        expect(fn () => $catat($berlaku, $hariIni))->toThrow(TaxIdentityRejected::class, 'NPWP karyawan ini kosong.');
    }

    expect($catat('2027-02-01', '2027-03-15')->fresh()->status)->toBe(TaxIdentityStatus::OwnNpwp);
});

it('tidak menganggap status digantikan oleh catatan yang dibatalkan atau milik karyawan lain saat mencatat', function () {
    $karyawan = Employee::factory()->create();
    TaxIdentityRecord::factory()->for($karyawan)->voided()->create(['effective_from' => '2027-02-01']);
    TaxIdentityRecord::factory()->create(['effective_from' => '2027-02-01']);

    expect(fn () => catatIdentitasPajak($karyawan, TaxIdentityStatus::OwnNpwp))->toThrow(TaxIdentityRejected::class, 'NPWP karyawan ini kosong.');
});

it('memakai data karyawan yang tersimpan, bukan yang ada di model basi', function () {
    $basi = Employee::factory()->foreigner()->withNpwp()->create();
    Employee::query()->findOrFail($basi->id)->forceFill(['npwp_number' => null])->save();

    expect(fn () => catatIdentitasPajak($basi, TaxIdentityStatus::OwnNpwp))->toThrow(TaxIdentityRejected::class, 'NPWP karyawan ini kosong.');
});

it('menyimpan subjek pajak luar negeri dan tanpa identitas valid, walau NIK dan NPWP kosong', function (TaxIdentityStatus $status) {
    expect(catatIdentitasPajak(Employee::factory()->foreigner()->create(), $status)->fresh()->status)->toBe($status);
})->with([TaxIdentityStatus::ForeignTaxSubject, TaxIdentityStatus::NoValidIdentity]);

it('menolak mencatat "belum diperiksa"', function () {
    expect(fn () => catatIdentitasPajak(Employee::factory()->create(), TaxIdentityStatus::Unchecked))
        ->toThrow(TaxIdentityRejected::class, '"Belum diperiksa" bukan hasil pemeriksaan. Pilih status lain.');
});

it('menolak tanggal yang membawa jam', function (string $berlaku, string $diperiksa, string $hariIni) {
    expect(fn () => catatIdentitasPajak(Employee::factory()->create(), TaxIdentityStatus::RegisteredNik, $berlaku, $diperiksa, $hariIni))
        ->toThrow(InvalidArgumentException::class, 'Tanggal tidak boleh membawa jam: 2027-03-10 07:00:00');
})->with([
    ['2027-03-10 07:00:00', '2027-03-10', '2027-03-10'],
    ['2027-03-10', '2027-03-10 07:00:00', '2027-03-10'],
    ['2027-03-10', '2027-03-10', '2027-03-10 07:00:00'],
]);

it('mencatat pemeriksaan ulang yang hasilnya sama sebagai baris baru', function () {
    $karyawan = Employee::factory()->create();
    catatIdentitasPajak($karyawan, TaxIdentityStatus::RegisteredNik, '2027-01-01', '2026-12-20');
    catatIdentitasPajak($karyawan, TaxIdentityStatus::RegisteredNik, '2027-03-10', '2027-03-10');

    expect(DB::table('tax_identity_records')->whereNull('voided_at')->orderBy('id')->pluck('checked_on', 'effective_from')->all())
        ->toBe(['2027-01-01' => '2026-12-20', '2027-03-10' => '2027-03-10']);
});

it('menolak catatan kedua di tanggal berlaku yang sama, kecuali yang lama dibatalkan', function () {
    $lama = catatIdentitasPajak($karyawan = Employee::factory()->create(), TaxIdentityStatus::RegisteredNik);

    expect(fn () => catatIdentitasPajak($karyawan, TaxIdentityStatus::NoValidIdentity))
        ->toThrow(TaxIdentityRejected::class, 'Status identitas pajak karyawan ini sudah dicatat untuk tanggal berlaku yang sama.')
        // Tanggal yang sama untuk karyawan lain.
        ->and(catatIdentitasPajak(Employee::factory()->create(), TaxIdentityStatus::RegisteredNik)->exists)->toBeTrue();

    $lama->forceFill(['voided_at' => now()])->save();
    expect(catatIdentitasPajak($karyawan, TaxIdentityStatus::NoValidIdentity)->exists)->toBeTrue();
});

it('tidak menyebut galat lain sebagai tanggal ganda', function () {
    $lama = TaxIdentityRecord::factory()->create();
    TaxIdentityRecord::creating(fn (TaxIdentityRecord $baru) => $baru->forceFill(['id' => $lama->id]));

    expect(fn () => catatIdentitasPajak(Employee::factory()->create(), TaxIdentityStatus::RegisteredNik))
        ->toThrow(QueryException::class, 'tax_identity_records_pkey');
});

it('tidak mengirim atau menampilkan NIK dan NPWP, maupun bentuk terenkripsinya, saat mencatat dan mengoreksi', function () {
    // Garis miring dibiarkan, supaya nomor terenkripsi yang memuatnya tetap dikenali.
    $json = fn (mixed $isi): string => json_encode($isi, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $karyawan = Employee::factory()->withNpwp()->create();
    $kosong = Employee::factory()->create();
    $nomor = [
        ...array_values((array) DB::table('employees')->where('id', $karyawan->id)->first(['nik', 'nik_index', 'npwp_number', 'npwp_number_index'])),
        ...array_values((array) DB::table('employees')->where('id', $kosong->id)->first(['nik', 'nik_index'])),
        $karyawan->nik, $karyawan->npwp_number, $kosong->nik,
    ];
    expect(array_filter($nomor))->toHaveCount(9);

    $jejak = '';
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$jejak, $json) {
        $jejak .= $log->message.' '.($log->context['exception'] ?? '').$json(array_diff_key($log->context, ['exception' => true]));
    });
    DB::connection()->beforeExecuting(function (string $sql, array $isian) use (&$jejak, $json) {
        $jejak .= $sql.$json($isian);
    });

    $koreksi = fn (TaxIdentityRecord $salah): TaxIdentityRecord => app(CorrectTaxIdentity::class)
        ->handle($salah, TaxIdentityStatus::RegisteredNik, new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-03-10'), User::factory()->create(), new DateTimeImmutable('2027-03-15'));
    $catatan = catatIdentitasPajak($karyawan, TaxIdentityStatus::OwnNpwp);
    $pengganti = $koreksi($catatan);

    foreach ([
        fn () => catatIdentitasPajak($kosong, TaxIdentityStatus::OwnNpwp),
        fn () => catatIdentitasPajak($karyawan, TaxIdentityStatus::RegisteredNik),
        fn () => $koreksi($catatan),
    ] as $ditolak) {
        try {
            $ditolak();
        } catch (TaxIdentityRejected $galat) {
            report($galat);
        }
    }

    // Kalau galatnya tidak sampai ke log, tidak ada yang diperiksa.
    expect(substr_count($jejak, 'TaxIdentityRejected'))->toBeGreaterThanOrEqual(3)->and($jejak)->toContain('insert into "tax_identity_records"', 'insert into "audits"')
        // Baris karyawannya tidak dimuat utuh, karena nomornya akan ikut terbaca.
        ->not->toContain('select * from "employees"');

    $semua = $jejak.$json([$catatan, $pengganti, DB::table('audits')->get(), DB::table('tax_identity_records')->get()]);
    expect(array_filter($nomor, fn (string $satu): bool => str_contains($semua, $satu)))->toBe([]);
});
