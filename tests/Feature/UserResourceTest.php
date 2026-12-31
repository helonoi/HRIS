<?php

// Semua pengguna, peran, dan email di sini karangan.

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\SystemRole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->admin = User::factory()->withAppAuthentication()->create(['name' => 'Admin Fiktif', 'email' => 'admin@contoh.test']);
    Artisan::call('core:beri-system-admin', ['email' => $this->admin->email]);
    [$this->staf, $this->kasir] = array_map(fn (string $nama): Role => Role::query()->createQuietly(['name' => $nama]), ['Staf Fiktif', 'Kasir Fiktif']);
    $this->budi = User::factory()->withAppAuthentication()->createQuietly(['name' => 'Budi Fiktif', 'email' => 'budi@contoh.test'])->assignRole($this->staf);
    $this->alamatBudi = "/admin/pengguna/{$this->budi->id}/ubah";
    $this->auditAwal = (int) DB::table('audits')->max('id');
    $this->masukAdmin = fn (): PeramburUji => new PeramburUji($this)->masuk($this->admin);
    // Pengguna lain, dengan izin lewat peran bernama `Peran Fiktif`.
    $this->masukDenganIzin = function (string ...$izin): PeramburUji {
        $this->siti = User::factory()->withRole()->withAppAuthentication()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
        Role::findByName('Peran Fiktif')->givePermissionTo(array_map(fn (string $nama) => Permission::findOrCreate($nama), $izin));

        return new PeramburUji($this)->masuk($this->siti);
    };
});

/** @return list<string> */
function namaPeranPengguna(User $user): array
{
    return $user->roles()->pluck('name')->sort()->values()->all();
}

/** @return list<array{string, int|null, int, array<string, string>, array<string, string>}> kejadian, pelaku, subjek, nilai lama, dan nilai baru */
function auditPenggunaSejakAwal(): array
{
    return DB::table('audits')->where('id', '>', test()->auditAwal)->orderBy('id')->get()
        ->map(fn (object $baris): array => [$baris->event, $baris->user_id, $baris->auditable_id, json_decode($baris->old_values, true), json_decode($baris->new_values, true)])->all();
}

/** @return list<array{int, string, string, int|null}> */
function aksesHalamanPengguna(): array
{
    return DB::table('access_logs')->orderBy('id')->get()
        ->map(fn (object $baris): array => [$baris->user_id, $baris->action, $baris->subject_type, $baris->subject_id])->all();
}

test('system admin melihat daftar, lalu memberi dan mencabut peran', function () {
    $this->budi->assignRole($this->kasir);
    $tanpaPeran = User::factory()->createQuietly(['name' => 'Cici Fiktif', 'email' => 'cici@contoh.test']);
    $browser = ($this->masukAdmin)();
    DB::enableQueryLog();
    $browser->buka('/admin/pengguna')->assertOk()->assertDontSee('fi-global-search', false)->assertSeeTextInOrder([
        'Nama', 'Email', 'Peran', 'Admin Fiktif', 'Akun Anda sendiri, perannya hanya bisa diubah orang lain.', 'admin@contoh.test', SystemRole::SystemAdmin->value,
        'Budi Fiktif', 'budi@contoh.test', 'Fiktif', 'Ubah', 'Cici Fiktif', 'cici@contoh.test', 'Belum ada peran', 'Ubah',
    ]);
    // Satu query untuk peran semua baris, dan satu untuk peran pelaku.
    expect(preg_grep('/^select "roles"\.\*.*"model_has_roles"/', array_column(DB::getQueryLog(), 'query')))->toHaveCount(2);

    // Judulnya tanpa nama orang, karena judul tersimpan di riwayat browser.
    $browser->buka($this->alamatBudi)->assertOk()->assertSeeText(['Budi Fiktif', 'budi@contoh.test', 'Kasir Fiktif', 'Ubah Pengguna'])->assertDontSeeText('Ubah Budi');
    $browser->panggil(EditUser::class, 'save', ['data.peran' => [(string) $this->kasir->id, (string) Role::findByName(SystemRole::SystemAdmin->value)->id]])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/pengguna'));

    expect([namaPeranPengguna($this->budi), namaPeranPengguna($tanpaPeran)])->toBe([['Kasir Fiktif', 'System Admin'], []])
        ->and(auditPenggunaSejakAwal())->toBe([
            ['peran_diganti', $this->admin->id, $this->budi->id, ['peran' => 'Kasir Fiktif, Staf Fiktif'], ['peran' => 'Kasir Fiktif, System Admin']],
        ]);
});

test('setiap halaman butuh izinnya sendiri, dan hanya yang dibuka tercatat', function (array $izin, array $status) {
    $browser = ($this->masukDenganIzin)(...$izin);
    $hasil = array_map(fn (string $alamat): int => $browser->buka($alamat)->status(), ['/admin/pengguna', $this->alamatBudi]);
    $akses = [[$this->siti->id, 'lihat', User::class, null], [$this->siti->id, 'lihat', User::class, $this->budi->id]];

    expect($hasil)->toBe($status)->and(aksesHalamanPengguna())->toBe(array_values(array_filter($akses, fn (int $ke): bool => $status[$ke] === 200, ARRAY_FILTER_USE_KEY)))
        ->and($this->siti->can('view', $this->budi))->toBe(in_array('View:User', $izin, true));
})->with([
    'tanpa izin' => [[], [403, 403]],
    'tanpa ViewAny' => [['View:User', 'Update:User'], [403, 403]],
    'daftar' => [['ViewAny:User', 'View:User'], [200, 403]],
    'ubah' => [['ViewAny:User', 'Update:User'], [200, 200]],
]);

test('halaman dicatat sekali saat dibuka, dan tidak tampil bila pencatatannya gagal', function () {
    $browser = ($this->masukAdmin)();
    $browser->buka('/admin/pengguna');
    $browser->panggil(ListUsers::class, '$refresh', ['tableSearch' => 'budi'])->assertOk();
    $browser->buka($this->alamatBudi);
    $browser->panggil(EditUser::class, 'save', [], [false])->assertOk();
    // Disimpan tanpa mengubah isian, jadi peran yang sudah dipegang harus sudah tercentang.
    expect([array_column(aksesHalamanPengguna(), 3), namaPeranPengguna($this->budi)])->toBe([[null, $this->budi->id], ['Staf Fiktif']]);

    // Dengan mode debug, halaman galatnya menampilkan potongan kode tes ini, termasuk email yang dicari.
    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('Galat karangan'));
    foreach (['/admin/pengguna', $this->alamatBudi] as $alamat) {
        $browser->buka($alamat)->assertServerError()->assertDontSee('budi@contoh.test');
    }
});

test('peran sendiri tidak bisa diubah, juga lewat halaman yang dibuka orang lain', function () {
    $browser = ($this->masukDenganIzin)('ViewAny:User', 'Update:User');
    $alamat = "/admin/pengguna/{$this->siti->id}/ubah";
    $browser->buka('/admin/pengguna')->assertSee($this->alamatBudi, false)->assertDontSee($alamat, false);
    $browser->buka($alamat)->assertForbidden();

    $admin = ($this->masukAdmin)();
    $admin->buka($alamat)->assertOk();
    $browser->snapshot = $admin->snapshot;
    $browser->panggil(EditUser::class, 'save', ['data.peran' => [(string) $this->staf->id]])->assertForbidden();

    expect([namaPeranPengguna($this->siti), auditPenggunaSejakAwal()])->toBe([['Peran Fiktif'], []]);
});

test('peran yang tidak terdaftar ditolak tanpa perubahan', function () {
    $browser = ($this->masukAdmin)();
    $browser->buka($this->alamatBudi);
    $browser->panggil(EditUser::class, 'save', ['data.peran' => [(string) $this->kasir->id, '999999']])->assertOk();

    expect($browser->galat(EditUser::class))->toBe(['data.peran.1' => ['Peran yang dipilih tidak terdaftar.']])
        ->and([namaPeranPengguna($this->budi), auditPenggunaSejakAwal()])->toBe([['Staf Fiktif'], []]);
});

test('akun tidak bisa dibuat, diganti datanya, atau dihapus lewat panel walau izinnya dikarang', function () {
    $browser = ($this->masukDenganIzin)('ViewAny:User', 'View:User', 'Update:User', 'Create:User', 'Delete:User', 'DeleteAny:User');
    expect(array_map(fn (string $aksi): bool => $this->siti->can($aksi, $aksi === 'delete' ? $this->budi : User::class), ['create', 'delete', 'deleteAny']))->toBe([false, false, false]);
    $semula = User::query()->orderBy('id')->get()->map->getAttributes()->all();
    $id = (string) $this->budi->id;

    foreach (['/admin/pengguna/tambah', '/admin/pengguna/create'] as $alamat) {
        $browser->buka($alamat)->assertNotFound();
    }

    foreach ([
        [EditUser::class, $this->alamatBudi, 'delete', []],
        [ListUsers::class, '/admin/pengguna', 'create', []],
        [ListUsers::class, '/admin/pengguna', 'edit', ['table' => true, 'recordKey' => $id]],
        [ListUsers::class, '/admin/pengguna', 'delete', ['table' => true, 'recordKey' => $id]],
        [ListUsers::class, '/admin/pengguna', 'delete', ['table' => true, 'bulk' => true]],
    ] as [$halaman, $alamat, $aksi, $konteks]) {
        $browser->buka($alamat)->assertOk()->assertDontSeeText(['Hapus', 'Buat pengguna']);
        $browser->panggil($halaman, 'mountAction', isset($konteks['bulk']) ? ['selectedTableRecords' => [$id]] : [], [$aksi, [], $konteks])->assertOk();
        $browser->panggil($halaman, 'callMountedAction')->assertOk();
    }

    $browser->buka($this->alamatBudi)->assertDontSee('wire:model="data.name"', false)->assertDontSee('wire:model="data.email"', false);
    // Perannya berganti, jadi penyimpanannya benar-benar berjalan.
    $browser->panggil(EditUser::class, 'save', ['data.name' => 'Nama Paksa', 'data.email' => 'paksa@contoh.test', 'data.password' => 'password-paksa', 'data.peran' => []])->assertOk();
    expect(User::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($semula)
        ->and([namaPeranPengguna($this->budi), array_column(auditPenggunaSejakAwal(), 0)])->toBe([[], ['peran_diganti']]);
});

test('dua orang yang mengubah pengguna yang sama tidak saling menimpa', function () {
    $pertama = ($this->masukAdmin)();
    $kedua = ($this->masukDenganIzin)('ViewAny:User', 'Update:User');
    [$staf, $kasir, $fiktif] = array_map(fn (Role $peran): string => (string) $peran->id, [$this->staf, $this->kasir, Role::findByName('Peran Fiktif')]);
    $pertama->buka($this->alamatBudi);
    $kedua->buka($this->alamatBudi);

    $pertama->panggil(EditUser::class, 'save', ['data.peran' => [$kasir]]);
    // Tetap di halaman: simpanan berikutnya dihitung dari simpanan ini, bukan dari saat halaman dibuka.
    $kedua->panggil(EditUser::class, 'save', ['data.peran' => [$staf, $fiktif]], [false]);
    expect(namaPeranPengguna($this->budi))->toBe(['Kasir Fiktif', 'Peran Fiktif']);
    // Isi semula hanya boleh datang dari server.
    $kedua->panggil(EditUser::class, 'save', ['opened' => []])->assertServerError();
    $kedua->panggil(EditUser::class, 'save', ['data.peran' => [$staf]])->assertOk();

    expect(namaPeranPengguna($this->budi))->toBe(['Kasir Fiktif']);
});

test('pencarian menemukan nama dan email tanpa masuk alamat halaman', function () {
    $browser = ($this->masukAdmin)();
    // Kata cari di alamat diabaikan, jadi tautan seperti itu juga tidak berguna.
    $browser->buka('/admin/pengguna?search=budi')->assertSeeText(['Budi Fiktif', 'Admin Fiktif']);

    foreach (['BUDI@contoh.test', 'budi fik'] as $kata) {
        $respons = $browser->panggil(ListUsers::class, '$refresh', ['tableSearch' => $kata])->assertOk();
        expect($respons->json('components.0.effects.html'))->toContain('Budi Fiktif')->not->toContain('admin@contoh.test')
            ->and(array_keys($respons->json('components.0.effects.url') ?? []))->not->toContain('tableSearch');
    }
});

test('jawaban ke browser tidak memuat rahasia akun', function () {
    $browser = ($this->masukAdmin)();
    $isi = array_map(fn (TestResponse $respons): string => (string) $respons->assertOk()->getContent(), [
        $browser->buka('/admin/pengguna'),
        $browser->panggil(ListUsers::class, '$refresh', ['tableSearch' => 'contoh']),
        $browser->buka($this->alamatBudi),
        $browser->panggil(EditUser::class, 'save', ['data.peran' => [(string) $this->kasir->id]], [false]),
    ]);
    // Di HTML dan JSON, tanda kutip dan garis miring ditulis dengan cara lain.
    $isi = stripslashes(stripslashes(html_entity_decode(implode("\n", $isi), ENT_QUOTES)));
    expect($isi)->toContain('budi@contoh.test');

    foreach ([$this->admin->fresh(), $this->budi->fresh()] as $user) {
        $rahasia = [
            ...array_map($user->getRawOriginal(...), ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes']),
            $user->getAppAuthenticationSecret(), ...$user->getAppAuthenticationRecoveryCodes(),
        ];
        expect(array_filter($rahasia))->toHaveCount(7)->and(array_filter($rahasia, fn (string $nilai): bool => str_contains($isi, $nilai)))->toBe([]);
    }
});
