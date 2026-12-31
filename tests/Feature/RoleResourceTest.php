<?php

// Semua pengguna, peran, dan izin di sini karangan.

use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Enums\SystemRole;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:beri-system-admin', ['email' => $this->admin->email]);
    // Halamannya belum ada, dan aksi kedua belum punya terjemahan.
    array_map(fn (string $izin) => Permission::create(['name' => $izin]), ['Update:Karangan', 'BukaKunci:Karangan']);
    $this->peran = Role::query()->createQuietly(['name' => 'Staf Fiktif'])->givePermissionTo('View:User', 'Update:Karangan');
    $this->alamatUbah = "/admin/peran/{$this->peran->id}/ubah";
    $this->auditAwal = (int) DB::table('audits')->max('id');
    $this->masukAdmin = fn (): PeramburUji => new PeramburUji($this)->masuk($this->admin);
    // Pengguna lain, dengan izin lewat peran bernama `Peran Fiktif`.
    $this->masukStaf = function (string ...$izin): PeramburUji {
        $this->staf = User::factory()->withRole()->withAppAuthentication()->createQuietly();
        Role::findByName('Peran Fiktif')->givePermissionTo($izin);

        return new PeramburUji($this)->masuk($this->staf);
    };
});

/** @return list<string> */
function izinPeran(Role $peran): array
{
    return $peran->permissions()->pluck('name')->sort()->values()->all();
}

/** @return list<array{string, int|null, array<string, string>, array<string, string>}> kejadian, pelaku, nilai lama, dan nilai baru */
function auditSejakAwal(): array
{
    return DB::table('audits')->where('id', '>', test()->auditAwal)->orderBy('id')->get()
        ->map(fn (object $baris): array => [$baris->event, $baris->user_id, json_decode($baris->old_values, true), json_decode($baris->new_values, true)])->all();
}

test('system admin membuka daftar, membuat peran, dan mengubahnya', function () {
    $browser = ($this->masukAdmin)();
    User::factory()->count(3)->createQuietly()->each->assignRole($this->peran);
    DB::enableQueryLog();
    $browser->buka('/admin/peran')->assertOk()->assertSeeTextInOrder(['Nama peran', 'Jumlah izin', 'Jumlah pengguna', 'Staf Fiktif', '2', '3', 'Ubah']);
    // Dihitung sekali untuk semua peran, bukan sekali per baris.
    expect(preg_grep('/from "(role_has_permissions|permissions" inner join "role_has)/', array_column(DB::getQueryLog(), 'query')))->toHaveCount(1);
    $browser->buka('/admin/peran/tambah')->assertOk()->assertDontSeeText('Buat & buat lainnya')->assertDontSee('fi-global-search', false);
    $browser->panggil(CreateRole::class, 'create', ['data.name' => '  Peran Baru  ', 'data.izin.User' => ['View:User', 'ViewAny:User']])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/peran'));
    $peran = Role::findByName('Peran Baru');
    expect(izinPeran($peran))->toBe(['View:User', 'ViewAny:User']);

    $browser->buka("/admin/peran/{$peran->id}/ubah")->assertOk();
    $browser->panggil(EditRole::class, 'save', ['data.name' => 'Peran Lain', 'data.izin.User' => ['View:User'], 'data.izin.Role' => ['View:Role']])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/peran'));

    expect([$peran->fresh()->name, izinPeran($peran)])->toBe(['Peran Lain', ['View:Role', 'View:User']])
        ->and(auditSejakAwal())->toBe([
            ['created', $this->admin->id, [], ['name' => 'Peran Baru', 'guard_name' => 'web']],
            ['izin_peran_diganti', $this->admin->id, ['izin_dicabut' => ''], ['izin_ditambah' => 'View:User, ViewAny:User']],
            ['izin_peran_diganti', $this->admin->id, ['izin_dicabut' => 'ViewAny:User'], ['izin_ditambah' => 'View:Role']],
            ['updated', $this->admin->id, ['name' => 'Peran Baru'], ['name' => 'Peran Lain']],
        ]);
});

test('setiap halaman butuh izinnya sendiri', function (array $izin, array $status) {
    $browser = ($this->masukStaf)(...$izin);
    $hasil = array_map(fn (string $alamat): int => $browser->buka($alamat)->status(), ['/admin/peran', '/admin/peran/tambah', $this->alamatUbah]);

    expect($hasil)->toBe($status);
})->with([
    'tanpa izin' => [[], [403, 403, 403]],
    'tanpa ViewAny' => [['View:Role', 'Create:Role', 'Update:Role', 'Delete:Role'], [403, 403, 403]],
    'daftar' => [['ViewAny:Role', 'View:Role'], [200, 403, 403]],
    'tambah' => [['ViewAny:Role', 'Create:Role'], [200, 200, 403]],
    'ubah' => [['ViewAny:Role', 'Update:Role'], [200, 403, 200]],
]);

test('tanpa Update:Role hanya bisa membuat peran kosong', function () {
    $browser = ($this->masukStaf)('ViewAny:Role', 'Create:Role');
    $browser->buka('/admin/peran/tambah')->assertDontSee('data.izin', false);
    $browser->panggil(CreateRole::class, 'create', ['data.name' => 'Peran Kosong'])->assertOk();
    expect(izinPeran(Role::findByName('Peran Kosong')))->toBe([]);

    // Dikirim paksa: Action menolak, dan peran yang sudah terlanjur dibuat ikut batal.
    $browser->buka('/admin/peran/tambah');
    $browser->panggil(CreateRole::class, 'create', ['data.name' => 'Peran Paksa', 'data.izin' => ['User' => ['View:User']]])->assertForbidden();
    expect(Role::query()->where('name', 'Peran Paksa')->exists())->toBeFalse()
        ->and(array_column(auditSejakAwal(), 0))->toBe(['created']);
});

test('peran sendiri dan peran system admin tidak bisa diubah', function () {
    $browser = ($this->masukStaf)('ViewAny:Role', 'Update:Role');
    $alamat = fn (string $nama): string => '/admin/peran/'.Role::findByName($nama)->id.'/ubah';
    $daftar = $browser->buka('/admin/peran')->assertSee($this->alamatUbah, false)
        ->assertSeeText(['Peran bawaan aplikasi, tidak bisa diubah.', 'Peran Anda sendiri, hanya bisa diubah orang lain.']);

    foreach (['Peran Fiktif', SystemRole::SystemAdmin->value] as $nama) {
        $daftar->assertDontSee($alamat($nama), false);
        $browser->buka($alamat($nama))->assertForbidden();
    }

    // Menjadi peran pelaku sesudah halamannya dibuka.
    $browser->buka($this->alamatUbah)->assertOk();
    $this->staf->assignRole($this->peran);
    $browser->panggil(EditRole::class, 'save', ['data.name' => 'Nama Paksa', 'data.izin.Role' => ['View:Role']])->assertForbidden();

    // Di tengah penyimpanan, sesudah halamannya memeriksa hak akses. Izinnya tidak ikut diubah.
    $this->staf->removeRole($this->peran);
    DB::listen(fn (QueryExecuted $query) => str_starts_with($query->sql, 'select count(*) as "aggregate" from "roles" where "name"') && $this->staf->assignRole($this->peran));
    $browser->panggil(EditRole::class, 'save', ['data.name' => 'Nama Paksa'])->assertForbidden();
    expect([$this->peran->fresh()->name, izinPeran($this->peran), auditSejakAwal()])->toBe(['Staf Fiktif', ['Update:Karangan', 'View:User'], []]);
});

test('izin yang tidak terdaftar ditolak tanpa perubahan', function (array $isian, string $kolom) {
    $browser = ($this->masukAdmin)();
    $jumlah = Role::query()->count();

    foreach ([CreateRole::class => ['/admin/peran/tambah', 'create'], EditRole::class => [$this->alamatUbah, 'save']] as $halaman => [$alamat, $method]) {
        $browser->buka($alamat);
        $browser->panggil($halaman, $method, ['data.name' => 'Nama Baru', ...$isian])->assertOk();
        expect($browser->galat($halaman))->toBe([$kolom => ['Izin yang dipilih tidak terdaftar.']]);
    }

    expect([Role::query()->count(), $this->peran->fresh()->name, izinPeran($this->peran), auditSejakAwal()])
        ->toBe([$jumlah, 'Staf Fiktif', ['Update:Karangan', 'View:User'], []]);
})->with([
    'di kelompok yang ada' => [['data.izin.Role' => ['View:Role', 'Hapus:Role']], 'data.izin.Role.1'],
    'di kelompok lain' => [['data.izin.Role' => ['View:User']], 'data.izin.Role.0'],
    'di model karangan' => [['data.izin.Palsu' => ['View:Palsu']], 'data.izin'],
]);

test('dua orang yang mengubah peran yang sama tidak saling menimpa', function () {
    $pertama = ($this->masukAdmin)();
    $kedua = ($this->masukStaf)('ViewAny:Role', 'Update:Role');
    $pertama->buka($this->alamatUbah);
    $kedua->buka($this->alamatUbah);

    $pertama->panggil(EditRole::class, 'save', ['data.name' => 'Staf Baru', 'data.izin.User' => [], 'data.izin.Role' => ['View:Role']]);
    // Tetap di halaman: simpanan kedua dihitung dari simpanan pertama, bukan dari saat halaman dibuka.
    $kedua->panggil(EditRole::class, 'save', ['data.izin.Role' => ['ViewAny:Role']], [false]);
    expect([$this->peran->fresh()->name, izinPeran($this->peran)])->toBe(['Staf Baru', ['Update:Karangan', 'View:Role', 'ViewAny:Role']]);
    // Isi semula hanya boleh datang dari server.
    $kedua->panggil(EditRole::class, 'save', ['opened.permissions' => []])->assertServerError();
    $kedua->panggil(EditRole::class, 'save', ['data.izin.Role' => []])->assertOk();

    expect(izinPeran($this->peran))->toBe(['Update:Karangan', 'View:Role']);
});

test('perubahan izin batal bila namanya gagal disimpan', function () {
    $browser = ($this->masukAdmin)();
    $browser->buka($this->alamatUbah);
    Role::updating(fn () => throw new RuntimeException('Galat karangan'));
    $browser->panggil(EditRole::class, 'save', ['data.name' => 'Staf Baru', 'data.izin.User' => []])->assertServerError();

    expect([izinPeran($this->peran), auditSejakAwal()])->toBe([['Update:Karangan', 'View:User'], []]);
});

test('nama peran yang salah ditolak', function (string $nama, string $pesan) {
    $browser = ($this->masukAdmin)();
    $browser->buka('/admin/peran/tambah');
    $browser->panggil(CreateRole::class, 'create', ['data.name' => $nama]);

    expect($browser->galat(CreateRole::class))->toBe(['data.name' => [$pesan]])->and(auditSejakAwal())->toBe([]);
})->with([
    'kosong' => ['  ', 'Nama peran wajib diisi.'],
    'terlalu panjang' => [str_repeat('a', 256), 'Nama peran maksimal 255 karakter.'],
    'kembar' => [' Staf Fiktif ', 'Nama peran sudah dipakai.'],
    'berkoma' => ['Staf, Fiktif', 'Nama peran tidak boleh memuat koma.'],
    'mirip system admin' => [" system \u{A0} ADMIN", 'Nama ini dipakai peran bawaan aplikasi. Pilih nama lain.'],
]);

test('izin tampil per halaman dengan nama yang mudah dibaca', function () {
    $halaman = ($this->masukAdmin)()->buka($this->alamatUbah)
        ->assertSeeTextInOrder(['Nama peran', 'Izin', 'Peran', 'Melihat daftar', 'Melihat rincian', 'Menambah', 'Mengubah', 'Menghapus', 'Pengguna', 'Karangan', 'Mengubah', 'Buka Kunci'])
        ->assertSee('value="Update:Role"', false);
    expect(strip_tags((string) $halaman->getContent()))->not->toMatch('/[A-Za-z]+:(Role|User|Karangan)\b/');

    Permission::query()->delete();
    Artisan::call('core:sinkron-izin');
    expect(Permission::query()->pluck('name')->reject(fn (string $izin): bool => Lang::has('izin.'.Str::before($izin, ':')))->all())->toBe([])
        ->and(Permission::query()->count())->toBeGreaterThan(0);
});

test('peran tidak bisa dihapus dari halaman mana pun', function () {
    $browser = ($this->masukAdmin)();
    $id = (string) $this->peran->id;

    foreach ([
        [EditRole::class, $this->alamatUbah, []],
        [ListRoles::class, '/admin/peran', ['table' => true, 'recordKey' => $id]],
        [ListRoles::class, '/admin/peran', ['table' => true, 'bulk' => true]],
    ] as [$halaman, $alamat, $konteks]) {
        $browser->buka($alamat)->assertDontSeeText('Hapus');
        $browser->panggil($halaman, 'mountAction', isset($konteks['bulk']) ? ['selectedTableRecords' => [$id]] : [], ['delete', [], $konteks])->assertOk();
        $browser->panggil($halaman, 'callMountedAction')->assertOk();
    }

    expect($this->peran->fresh())->not->toBeNull()->and(auditSejakAwal())->toBe([]);
});
