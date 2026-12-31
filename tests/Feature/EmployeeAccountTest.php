<?php

// Akun login karyawan yang keluar, masuk lagi, atau dilepas dari data karyawannya. Perintah penutupnya diuji di ClosedAccountTest. Nama dan email di sini karangan.

use App\Filament\Auth\EditProfile;
use App\Models\User;
use App\Modules\Core\Exceptions\AuditFailed;
use App\Modules\Organization\Actions\CancelEmployeeJoining;
use App\Modules\Organization\Actions\ExitEmployee;
use App\Modules\Organization\Actions\RejoinEmployee;
use App\Modules\Organization\Actions\SaveEmployee;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    $this->unit['branch']->forceFill(['time_zone' => BranchTimeZone::Jakarta])->saveQuietly();
    $this->akun = User::factory()->withRole()->withAppAuthentication()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
    $this->orang = Employee::factory()->createQuietly(['user_id' => $this->akun]);
    $this->hr = User::factory()->createQuietly();
    $this->pada = fn (string $waktu) => $this->travelTo(Carbon::parse($waktu)->utc());
    $this->bekerja = fn (array $isi = [], ?Employee $orang = null): EmployeeAssignment => AlatUjiPenempatan::tulis($orang ?? $this->orang, '2026-01-01', $this->unit, $isi);
    $this->keluar = fn (string $hariTerakhir, ?Employee $orang = null) => app(ExitEmployee::class)->handle($orang ?? $this->orang, new DateTimeImmutable($hariTerakhir), $this->hr);
    $this->masukLagi = fn (string $tanggal, array $isi = []) => app(RejoinEmployee::class)->handle(
        $this->orang, new DateTimeImmutable($tanggal), ...[...$this->unit, ...$isi], recorder: $this->hr, manager: ManagerOption::None);
    $this->batalkanTerakhir = fn () => app(VoidEmployeeAssignment::class)->handle(AlatUjiPenempatan::berlaku($this->orang)->get()->last());
    // Yang memuat pengguna di setiap permintaan, dan saat login.
    $this->terbuka = fn (?User $akun = null): bool => Auth::getProvider()->retrieveById(($akun ?? $this->akun)->id) !== null
        && Auth::getProvider()->retrieveByCredentials(['email' => ($akun ?? $this->akun)->email]) !== null;
    /** @return list<string> */
    $this->catatan = fn (): array => DB::table('audits')->where(['auditable_type' => User::class, 'auditable_id' => $this->akun->id])->orderBy('id')->pluck('event')->all();
    /** @return list<array{string, string|null, int|null}> Kejadian di akunnya, tanggal berlakunya, dan pelakunya. */
    $this->catatanLengkap = fn (): array => DB::table('audits')->where(['auditable_type' => User::class, 'auditable_id' => $this->akun->id])->orderBy('id')->get()
        ->map(fn (object $audit): array => [$audit->event, json_decode($audit->new_values, true)['berlaku_mulai'] ?? null, $audit->user_id])->all();
});

test('hari terakhir kerja masih terbuka dan besoknya tertutup, menurut zona waktu cabangnya', function (BranchTimeZone $zona, string $jam) {
    $this->unit['branch']->forceFill(['time_zone' => $zona])->saveQuietly();
    ($this->bekerja)();
    ($this->keluar)('2027-01-15');

    ($this->pada)("2027-01-15 23:59:59{$jam}");
    expect(($this->terbuka)())->toBeTrue();
    ($this->pada)("2027-01-16 00:00:00{$jam}");
    expect(($this->terbuka)())->toBeFalse();
})->with([
    'WIB' => [BranchTimeZone::Jakarta, '+07:00'], 'WITA' => [BranchTimeZone::Makassar, '+08:00'], 'WIT' => [BranchTimeZone::Jayapura, '+09:00'],
]);

test('sesi yang terbuka berhenti sesudah hari terakhir kerja, dan login berikutnya ditolak', function () {
    ($this->bekerja)();
    ($this->keluar)('2027-01-15');
    ($this->pada)('2027-01-15 23:50:00+07:00');
    $browser = new PeramburUji($this)->masuk($this->akun);
    $browser->buka('/admin/profile')->assertOk();

    ($this->pada)('2027-01-16 00:00:00+07:00');
    $browser->panggil(EditProfile::class, 'save')->assertRedirect('/admin/login');
    $browser->buka('/admin')->assertRedirect('/admin/login');
    $browser->isiPassword($this->akun->email)->assertOk();
    expect($browser->sudahMasuk())->toBeFalse();
});

test('akun tanpa karyawan, tanpa penempatan, atau milik karyawan lain tidak terpengaruh', function () {
    [$tanpaKaryawan, $baru, $lain] = User::factory()->count(3)->createQuietly();
    Employee::factory()->createQuietly(['user_id' => $baru]);
    ($this->bekerja)(orang: Employee::factory()->createQuietly(['user_id' => $lain]));
    ($this->bekerja)();
    ($this->keluar)('2026-06-30');
    ($this->pada)('2027-01-01 12:00:00+07:00');

    expect(array_map($this->terbuka, [$tanpaKaryawan, $baru, $lain, $this->akun]))->toBe([true, true, true, false]);
});

test('keluar yang dibatalkan membuka akun dengan peran yang sama, kecuali yang ditutup lewat perintah', function () {
    ($this->bekerja)();
    ($this->keluar)('2026-06-30');
    ($this->pada)('2026-07-10 12:00:00+07:00');
    Artisan::call('core:tutup-akun', ['email' => $this->akun->email]);
    ($this->batalkanTerakhir)();
    expect(($this->terbuka)())->toBeFalse();

    Artisan::call('core:buka-akun', ['email' => $this->akun->email]);
    expect(($this->terbuka)())->toBeTrue()
        ->and($this->akun->fresh()->getRoleNames()->all())->toBe(['Peran Fiktif']);
});

test('masuk lagi membuka akun mulai hari pertamanya di cabang barunya', function () {
    ($this->bekerja)();
    ($this->keluar)('2026-06-30');
    $cabangWita = Branch::factory()->for($this->unit['legalEntity'])->create(['time_zone' => BranchTimeZone::Makassar]);
    ($this->masukLagi)('2026-08-01', ['branch' => $cabangWita]);

    ($this->pada)('2026-07-31 23:59:59+08:00');
    expect(($this->terbuka)())->toBeFalse();
    ($this->pada)('2026-08-01 00:00:00+08:00');
    expect(($this->terbuka)())->toBeTrue();
});

test('batal bergabung menutup akun mulai tanggalnya, dengan WIT bila belum pernah punya cabang', function () {
    ($this->bekerja)(['status' => AssignmentStatus::Onboarding]);
    app(CancelEmployeeJoining::class)->handle($this->orang, new DateTimeImmutable('2026-01-01'), $this->hr);

    ($this->pada)('2025-12-31 23:59:59+09:00');
    expect(($this->terbuka)())->toBeTrue();
    ($this->pada)('2026-01-01 00:00:00+09:00');
    expect(($this->terbuka)())->toBeFalse();
});

test('akun yang dilepas atau diganti dari data karyawan ditutup, juga bila modelnya basi', function () {
    $simpan = fn (?User $akun, Employee $orang) => app(SaveEmployee::class)->handle('EMP 01', 'Siti Fiktif', $akun, $orang);
    $basi = $this->orang->fresh();
    $pengganti = User::factory()->createQuietly();
    $simpan($this->akun, $this->orang);
    expect(($this->terbuka)())->toBeTrue();

    $simpan($pengganti, $this->orang);
    expect(($this->terbuka)())->toBeFalse()
        ->and(($this->terbuka)($pengganti))->toBeTrue()
        ->and(($this->catatan)())->toBe(['akun_ditutup']);

    $simpan(null, $basi);
    expect(($this->terbuka)($pengganti))->toBeFalse()->and($this->orang->fresh()->user_id)->toBeNull();
});

test('akun tidak jadi dilepas bila penutupannya gagal dicatat', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan catatannya gagal.
    $akun = User::factory()->createQuietly(['id' => 9971030303030003]);
    $orang = Employee::factory()->createQuietly(['user_id' => $akun]);

    expect(fn () => app(SaveEmployee::class)->handle('EMP 01', 'Siti Fiktif', null, $orang))->toThrow(AuditFailed::class)
        ->and($orang->fresh()->user_id)->toBe($akun->id)
        ->and($akun->fresh()->closed_at)->toBeNull();
});

test('keluar, batal keluar, dan batal bergabung tercatat di akunnya beserta pelaku dan tanggal berlakunya', function () {
    Auth::login($this->hr);
    ($this->bekerja)(['status' => AssignmentStatus::Onboarding]);
    ($this->keluar)('2026-06-30');
    ($this->batalkanTerakhir)();
    app(CancelEmployeeJoining::class)->handle($this->orang, new DateTimeImmutable('2026-01-01'), $this->hr);

    expect(($this->catatanLengkap)())->toBe([
        ['akses_karyawan_ditutup', '2026-07-01', $this->hr->id],
        ['akses_karyawan_dibuka', '2026-07-01', $this->hr->id],
        ['akses_karyawan_ditutup', '2026-01-01', $this->hr->id],
    ]);
});

test('masuk lagi mencabut peran lamanya dan tercatat, juga bila tanggalnya dikoreksi atau dibatalkan', function () {
    Auth::login($this->hr);
    ($this->bekerja)();
    ($this->keluar)('2026-06-30');
    ($this->pada)('2026-07-10 12:00:00+07:00');
    ($this->masukLagi)('2026-08-01');
    expect($this->akun->fresh()->getRoleNames()->all())->toBe([]);

    AlatUjiPenempatan::koreksi(AlatUjiPenempatan::berlaku($this->orang)->get()->last(), tanggal: '2026-08-05');
    // Koreksi yang tidak memindahkan tanggal tidak mengubah aksesnya, jadi tidak dicatat.
    $cabangLain = Branch::factory()->for($this->unit['legalEntity'])->create();
    AlatUjiPenempatan::koreksi(AlatUjiPenempatan::berlaku($this->orang)->get()->last(), ['branch' => $cabangLain]);
    ($this->batalkanTerakhir)();

    expect(($this->catatanLengkap)())->toBe([
        ['akses_karyawan_ditutup', '2026-07-01', $this->hr->id],
        ['peran_diganti', null, $this->hr->id],
        ['akses_karyawan_dibuka', '2026-08-01', $this->hr->id],
        ['akses_karyawan_dibuka', '2026-08-05', $this->hr->id],
        ['akses_karyawan_ditutup', '2026-08-05', $this->hr->id],
    ]);
});

test('masuk lagi ditolak selama peran akunnya masih dipakai bekerja', function () {
    ($this->bekerja)();
    ($this->keluar)('2026-06-30');
    ($this->pada)('2026-06-30 23:59:59+07:00');
    $semula = [AlatUjiPenempatan::riwayat($this->orang), ($this->catatanLengkap)()];

    expect(fn () => ($this->masukLagi)('2026-08-01'))->toThrow(AssignmentRejected::class, 'Hari terakhir kerja karyawan ini belum lewat')
        ->and([AlatUjiPenempatan::riwayat($this->orang), ($this->catatanLengkap)()])->toBe($semula)
        ->and($this->akun->fresh()->getRoleNames()->all())->toBe(['Peran Fiktif']);

    // Tanpa peran, tidak ada yang tercabut.
    $this->akun->syncRoles([]);
    ($this->masukLagi)('2026-08-01');
    ($this->batalkanTerakhir)();

    // Sesudah hari terakhirnya, tanggal masuk yang sudah lewat pun diterima.
    $this->akun->assignRole('Peran Fiktif');
    ($this->pada)('2026-08-10 12:00:00+07:00');
    ($this->masukLagi)('2026-08-01');
    expect(($this->terbuka)())->toBeTrue()->and($this->akun->fresh()->getRoleNames()->all())->toBe([]);
});

test('keluar tidak jadi tercatat bila pencatatan di akunnya gagal', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan catatannya gagal.
    $orang = Employee::factory()->createQuietly(['user_id' => User::factory()->createQuietly(['id' => 9971030303030003])]);
    ($this->bekerja)(orang: $orang);

    expect(fn () => ($this->keluar)('2026-06-30', $orang))->toThrow(AuditFailed::class)
        ->and(AlatUjiPenempatan::riwayat($orang))->toBe(['2026-01-01 active']);
});
