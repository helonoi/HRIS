<?php

// Nama, email, dan peran di sini karangan.

use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Actions\ChangeRolePermissions;
use App\Modules\Core\Enums\SystemRole;
use App\Modules\Core\Exceptions\AuditFailed;
use App\Modules\Core\Services\RolePermissionWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

const IZIN_PERAN = ['ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'Delete:Role'];

beforeEach(function () {
    array_map(fn (string $izin) => Permission::create(['name' => $izin]), [...IZIN_PERAN, 'View:Employee', 'Update:Employee']);
    // Pembuatannya tidak dicatat, supaya `audits` hanya berisi perubahan izin.
    [$this->milikPelaku, $this->sistem, $this->lain] = array_map(
        fn (string $nama): Role => Role::query()->createQuietly(['name' => $nama]),
        ['Pengelola Fiktif', SystemRole::SystemAdmin->value, 'Peran Fiktif'],
    );
    $this->pelaku = User::factory()->createQuietly()->assignRole($this->milikPelaku->givePermissionTo(IZIN_PERAN));
    Auth::login($this->pelaku);
    $this->ubah = fn (Role $peran, array $beri = [], array $cabut = []): Role => app(ChangeRolePermissions::class)->handle($peran, $beri, $cabut);
});

/** @return list<array{string, array<string, string>, array<string, string>}> kejadian, nilai lama, dan nilai baru */
function auditIzin(): array
{
    return DB::table('audits')->orderBy('id')->get()
        ->map(fn (object $baris): array => [$baris->event, json_decode($baris->old_values, true), json_decode($baris->new_values, true)])->all();
}

test('peran sendiri dan peran system admin tidak bisa diubah atau dihapus walau semua izinnya dimiliki', function () {
    $boleh = fn (string $aksi): array => array_map(fn (Role $peran): bool => $this->pelaku->can($aksi, $peran), [$this->milikPelaku, $this->sistem, $this->lain]);

    expect(array_map($boleh, ['view', 'update', 'delete', 'deleteAny']))
        ->toBe([[true, true, true], [false, false, true], [false, false, true], [false, false, false]]);

    // Baru diberikan lewat permintaan lain, jadi belum ada di relasi yang sudah dimuat.
    User::find($this->pelaku->id)->assignRole($this->lain);
    expect([$boleh('update')[2], $boleh('delete')[2]])->toBe([false, false]);
});

test('setiap aksi butuh izinnya sendiri', function (string $aksi, string $izin) {
    $boleh = fn (): bool => $this->pelaku->fresh()->can($aksi, $this->lain);
    expect($boleh())->toBeTrue();
    $this->milikPelaku->revokePermissionTo($izin);
    expect($boleh())->toBeFalse();
})->with([['viewAny', 'ViewAny:Role'], ['view', 'View:Role'], ['create', 'Create:Role'], ['update', 'Update:Role'], ['delete', 'Delete:Role']]);

test('memberi dan mencabut izin tercatat beserta pelakunya, tanpa menghilangkan izin lain', function () {
    ($this->ubah)($this->lain, ['View:Employee', 'Update:Employee']);
    // Yang tidak mengubah apa pun tidak dicatat.
    ($this->ubah)($this->lain, ['View:Employee'], ['View:Role']);
    ($this->ubah)($this->lain, ['Create:Role'], ['View:Employee']);

    expect($this->lain->permissions()->pluck('name')->all())->toEqualCanonicalizing(['Create:Role', 'Update:Employee'])
        ->and(auditIzin())->toBe([
            ['izin_peran_diganti', ['izin_dicabut' => ''], ['izin_ditambah' => 'Update:Employee, View:Employee']],
            ['izin_peran_diganti', ['izin_dicabut' => 'View:Employee'], ['izin_ditambah' => 'Create:Role']],
        ])
        ->and((array) DB::table('audits')->distinct()->sole(['user_id', 'auditable_id', 'auditable_type']))
        ->toBe(['user_id' => $this->pelaku->id, 'auditable_id' => $this->lain->id, 'auditable_type' => Role::class]);
});

test('Action menolak peran sendiri, peran system admin, dan pelaku tanpa login', function () {
    $semula = DB::table('role_has_permissions')->count();
    // Nama yang diganti di memori saja tidak mengubah peran apa yang diperiksa.
    $this->sistem->name = 'Peran Fiktif Lain';

    expect(fn () => ($this->ubah)($this->milikPelaku, ['View:Employee']))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->ubah)($this->sistem, ['View:Employee']))->toThrow(AuthorizationException::class);
    Auth::logout();
    expect(fn () => ($this->ubah)($this->lain, ['View:Employee']))->toThrow(AuthorizationException::class)
        ->and([DB::table('role_has_permissions')->count(), auditIzin()])->toBe([$semula, []]);
});

test('peran dikunci sebelum diperiksa, dan izin lamanya bukan dari model yang basi', function () {
    $this->lain->load('permissions');
    Role::find($this->lain->id)->givePermissionTo('View:Employee');
    DB::enableQueryLog();
    ($this->ubah)($this->lain, cabut: ['View:Employee']);
    expect(auditIzin())->toBe([['izin_peran_diganti', ['izin_dicabut' => 'View:Employee'], ['izin_ditambah' => '']]]);
    $kunci = [DB::getQueryLog()[0]['query']];

    // GrantSystemAdmin memakai penulisnya langsung, tanpa kunci dari Action.
    DB::flushQueryLog();
    app(RolePermissionWriter::class)->write($this->lain, ['View:Employee'], []);
    expect([...$kunci, DB::getQueryLog()[0]['query']])->each->toStartWith('select * from "roles"')->toEndWith('for no key update');
});

test('izin yang tidak terdaftar ditolak tanpa perubahan', function (array $beri, array $cabut) {
    expect(fn () => ($this->ubah)($this->lain, $beri, $cabut))->toThrow(PermissionDoesNotExist::class)
        ->and([$this->lain->permissions()->count(), auditIzin()])->toBe([0, []]);
})->with(['diberi' => [['View:Employee', 'View:Karangan'], []], 'dicabut' => [['View:Employee'], ['View:Karangan']]]);

test('izin batal bila auditnya gagal ditulis', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan auditnya gagal.
    $peran = Role::query()->forceCreateQuietly(['id' => 9971030303030003, 'name' => 'Peran Fiktif Lain']);

    expect(fn () => ($this->ubah)($peran, ['View:Employee']))->toThrow(AuditFailed::class)
        ->and($peran->permissions()->count())->toBe(0);
});

test('izin yang dicabut tidak bertahan di cache Redis walau disimpan lagi sebelum commit', function () {
    config(['cache.default' => 'redis', 'permission.cache.key' => $kunci = 'uji:'.Str::uuid()]);
    app(PermissionRegistrar::class)->initializeCache();
    $staf = User::factory()->createQuietly()->assignRole($this->lain);
    ($this->ubah)($this->lain, ['View:Employee']);

    try {
        expect($staf->fresh()->can('View:Employee'))->toBeTrue();
        $lama = Cache::store('redis')->get($kunci);
        // Permintaan lain yang masih melihat data lama, sesaat sebelum commit.
        DB::listen(fn (QueryExecuted $query) => str_starts_with($query->sql, 'insert into "audits"') && Cache::store('redis')->put($kunci, $lama, 30));
        ($this->ubah)($this->lain, cabut: ['View:Employee']);
        app(PermissionRegistrar::class)->clearPermissionsCollection();

        expect($lama)->not->toBeEmpty()->and($staf->fresh()->can('View:Employee'))->toBeFalse();
    } finally {
        Cache::store('redis')->forget($kunci);
    }
});

test('pembuatan, penggantian nama, dan penghapusan peran tercatat', function () {
    $peran = Role::create(['name' => 'Staf Fiktif']);
    $peran->update(['name' => 'Staf Karangan']);
    $peran->delete();

    expect(auditIzin())->toBe([
        ['created', [], ['name' => 'Staf Fiktif', 'guard_name' => 'web']],
        ['updated', ['name' => 'Staf Fiktif'], ['name' => 'Staf Karangan']],
        ['deleted', ['name' => 'Staf Karangan', 'guard_name' => 'web'], []],
    ]);
});
