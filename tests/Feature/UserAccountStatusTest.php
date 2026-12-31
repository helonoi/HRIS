<?php

// Tombol tutup dan buka akun di halaman pengguna, lewat login sungguhan. Aturan penutupannya diuji di ClosedAccountTest
// dan EmployeeAccountTest. Semua nama, peran, dan email di sini karangan.

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use App\Modules\Organization\Actions\ExitEmployee;
use App\Modules\Organization\Models\Employee;
use Filament\Livewire\Notifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;
use Tests\Feature\PeramburUji;

const PENJELASAN_KELUAR = 'Pemilik akun ini tercatat sudah keluar atau batal bergabung';

beforeEach(function () {
    $akun = fn (string $nama): User => User::factory()->withRole()->withAppAuthentication()->createQuietly(['name' => "{$nama} Fiktif", 'email' => strtolower($nama).'@contoh.test']);
    [$this->admin, $this->budi, $this->siti] = array_map($akun, ['Admin', 'Budi', 'Siti']);
    Artisan::call('core:beri-system-admin', ['email' => $this->admin->email]);
    $this->auditAwal = (int) DB::table('audits')->max('id');
    $this->halaman = fn (User $user): string => "/admin/pengguna/{$user->id}/ubah";
    $this->masuk = fn (User $user): PeramburUji => new PeramburUji($this)->masuk($user);
    $this->beriIzin = fn (string ...$izin) => $this->siti->assignRole(Role::findOrCreate('Peran Berizin')->givePermissionTo(
        array_map(fn (string $nama) => Permission::findOrCreate($nama), $izin)));
    $this->keluarkan = function (User $user): void {
        $orang = Employee::factory()->createQuietly(['user_id' => $user]);
        AlatUjiPenempatan::tulis($orang, '2026-01-01', AlatUjiPenempatan::unit());
        app(ExitEmployee::class)->handle($orang, new DateTimeImmutable('2026-06-30'), $this->admin);
        $this->auditAwal = (int) DB::table('audits')->max('id');
    };
    /** @return list<array{string, int|null, int}> Kejadian, pelaku, dan akunnya. */
    $this->catatan = fn (): array => DB::table('audits')->where('id', '>', $this->auditAwal)->where('auditable_type', User::class)->orderBy('id')->get()
        ->map(fn (object $audit): array => [$audit->event, $audit->user_id, $audit->auditable_id])->all();
});

/** @return list<string> Judul semua pesan di halaman itu sesudah tombolnya ditekan dan disetujui. */
function tekanTombolAkun(PeramburUji $browser, string $tombol, bool $sudahDitekan = false): array
{
    $sudahDitekan || $browser->panggil(EditUser::class, 'mountAction', [], [$tombol])->assertOk();
    $kode = $browser->panggil(EditUser::class, 'callMountedAction')->assertOk()->headers->get('X-Filament-Notifications');
    $browser->panggil(Notifications::class, 'pullNotifications', [], [array_filter([$kode])])->assertOk();

    return collect(json_decode($browser->snapshot[Notifications::class], true)['data']['notifications'][0])->map(fn (array $pesan): string => $pesan[0]['title'])->values()->all();
}

test('system admin menutup lalu membuka akun orang lain, dan sesi orang itu mengikutinya', function () {
    [$admin, $budi] = [($this->masuk)($this->admin), ($this->masuk)($this->budi)];
    expect($budi->sudahMasuk())->toBeTrue();

    $admin->buka(($this->halaman)($this->budi))->assertOk()->assertSeeText(['Status akun', 'Terbuka', 'Tutup akun'])->assertDontSeeText(['Buka akun', PENJELASAN_KELUAR]);
    $admin->panggil(EditUser::class, 'mountAction', [], ['closeAccount'])->assertSee('Tutup akun Budi Fiktif?');
    // Tetap di halaman yang sama, jadi status dan tombolnya harus langsung berganti.
    $admin->panggil(EditUser::class, 'callMountedAction')->assertSee('Ditutup')->assertSee('Buka akun')->assertDontSee('Tutup akun');
    expect($this->budi->fresh()->closed_at)->not->toBeNull();
    $budi->buka('/admin')->assertRedirect('/admin/login');

    expect(tekanTombolAkun($admin, 'openAccount'))->toBe(['Akun dibuka'])
        ->and($budi->sudahMasuk())->toBeTrue()
        ->and($this->budi->fresh()->getRoleNames()->all())->toBe(['Peran Fiktif'])
        ->and(($this->catatan)())->toBe([
            ['akun_ditutup', $this->admin->id, $this->budi->id],
            ['akun_dibuka', $this->admin->id, $this->budi->id],
        ]);
});

test('tanpa izinnya, tombol tidak tampil dan permintaan langsungnya tidak mengubah apa pun', function () {
    ($this->beriIzin)('ViewAny:User', 'View:User', 'Update:User');
    $browser = ($this->masuk)($this->siti);
    $browser->buka(($this->halaman)($this->budi))->assertOk()->assertSeeText('Terbuka')->assertDontSeeText(['Tutup akun', 'Buka akun']);
    expect(tekanTombolAkun($browser, 'closeAccount'))->toBe([]);

    // Jendela konfirmasi yang sudah dibuka orang yang berizin, dikirim dari sesi Siti.
    $admin = ($this->masuk)($this->admin);
    $admin->buka(($this->halaman)($this->budi));
    $admin->panggil(EditUser::class, 'mountAction', [], ['closeAccount']);
    $browser->snapshot = $admin->snapshot;
    expect(tekanTombolAkun($browser, 'closeAccount', sudahDitekan: true))->toBe([]);

    $this->budi->forceFill(['closed_at' => now()])->saveQuietly();
    $browser->buka(($this->halaman)($this->budi))->assertSeeText('Ditutup')->assertDontSeeText(['Tutup akun', 'Buka akun']);
    expect(tekanTombolAkun($browser, 'openAccount'))->toBe([])
        ->and([$this->budi->fresh()->closed_at === null, ($this->catatan)()])->toBe([false, []]);
});

test('izin menutup akun tidak ikut memberi izin mengubah peran', function () {
    ($this->beriIzin)('ViewAny:User', 'View:User', 'SwitchAccount:User');
    ($this->masuk)($this->siti)->buka(($this->halaman)($this->budi))->assertForbidden();

    expect([$this->siti->can('switchAccount', $this->budi), $this->siti->can('update', $this->budi)])->toBe([true, false]);
});

test('akun sendiri tidak bisa ditutup, juga lewat halaman yang dibuka orang lain', function () {
    ($this->beriIzin)('ViewAny:User', 'Update:User', 'SwitchAccount:User');
    [$browser, $admin] = [($this->masuk)($this->siti), ($this->masuk)($this->admin)];
    $browser->buka(($this->halaman)($this->siti))->assertForbidden();

    $admin->buka(($this->halaman)($this->siti))->assertOk()->assertSeeText('Tutup akun');
    $admin->panggil(EditUser::class, 'mountAction', [], ['closeAccount'])->assertOk();
    $browser->snapshot = $admin->snapshot;
    $browser->panggil(EditUser::class, 'callMountedAction');

    expect([$this->siti->fresh()->closed_at, ($this->catatan)(), $this->siti->can('switchAccount', $this->siti)])->toBe([null, [], false])
        ->and($browser->sudahMasuk())->toBeTrue();
});

test('ketiga status tampil di daftar, dan dibaca dengan satu query per halaman', function () {
    ($this->keluarkan)($this->siti);
    $this->budi->forceFill(['closed_at' => now()])->saveQuietly();
    // Tertutup dengan kedua cara. Yang tampil alasan yang tidak bisa dibuka dari sini.
    ($this->keluarkan)(User::factory()->closed()->createQuietly(['name' => 'Tono Fiktif']));
    $admin = ($this->masuk)($this->admin);
    DB::enableQueryLog();

    $admin->buka('/admin/pengguna')->assertOk()->assertSeeTextInOrder([
        'Status akun', 'Admin Fiktif', 'Terbuka', 'Budi Fiktif', 'Ditutup', 'Siti Fiktif', 'Pemilik sudah keluar', 'Tono Fiktif', 'Pemilik sudah keluar',
    ]);
    $admin->buka(($this->halaman)($this->siti));
    // Di setiap halaman, satu untuk statusnya dan satu untuk sesi pelakunya sendiri.
    expect(preg_grep('/employee_assignments/', array_column(DB::getQueryLog(), 'query')))->toHaveCount(4);
});

test('akun orang yang sudah keluar tidak bisa dibuka atau ditutup dari sini, dan alasannya tampil', function (bool $ditutup) {
    $this->budi->forceFill(['closed_at' => $ditutup ? now() : null])->saveQuietly();
    ($this->keluarkan)($this->budi);
    $semula = $this->budi->fresh()->getRawOriginal('closed_at');
    $admin = ($this->masuk)($this->admin);

    $admin->buka(($this->halaman)($this->budi))->assertOk()->assertSeeText(['Pemilik sudah keluar', PENJELASAN_KELUAR])->assertDontSeeText(['Tutup akun', 'Buka akun']);
    expect([tekanTombolAkun($admin, 'openAccount'), tekanTombolAkun($admin, 'closeAccount')])->toBe([[], []])
        ->and([$this->budi->fresh()->getRawOriginal('closed_at'), ($this->catatan)()])->toBe([$semula, []]);
})->with(['ditutup juga' => true, 'hanya keluar' => false]);

test('klik kedua dari orang lain tidak membuka lagi akun yang baru ditutup', function () {
    ($this->beriIzin)('ViewAny:User', 'Update:User', 'SwitchAccount:User');
    [$pertama, $kedua] = [($this->masuk)($this->admin), ($this->masuk)($this->siti)];

    foreach ([$pertama, $kedua] as $browser) {
        $browser->buka(($this->halaman)($this->budi));
        $browser->panggil(EditUser::class, 'mountAction', [], ['closeAccount']);
    }

    expect(tekanTombolAkun($pertama, 'closeAccount', sudahDitekan: true))->toBe(['Akun ditutup'])
        ->and(tekanTombolAkun($kedua, 'closeAccount', sudahDitekan: true))->toBe([])
        ->and($this->budi->fresh()->closed_at)->not->toBeNull()
        ->and(($this->catatan)())->toBe([['akun_ditutup', $this->admin->id, $this->budi->id]]);
});

test('status akun tidak bisa ditanyakan langsung dari browser', function () {
    $admin = ($this->masuk)($this->admin);
    $admin->buka('/admin/pengguna');
    $admin->panggil(ListUsers::class, 'accountStatus', [], [$this->budi->id])->assertForbidden();
    $admin->buka(($this->halaman)($this->budi));
    $admin->panggil(EditUser::class, 'accountStatus')->assertForbidden();
});
