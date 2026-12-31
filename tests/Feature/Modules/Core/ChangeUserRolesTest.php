<?php

// Nama, email, dan peran di sini karangan.

use App\Models\User;
use App\Modules\Core\Actions\ChangeUserRoles;
use App\Modules\Core\Exceptions\AuditFailed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    [$this->satu, $this->dua] = [Role::create(['name' => 'Peran Satu']), Role::create(['name' => 'Peran Dua'])];
    // Pembuatannya tidak dicatat, supaya `audits` hanya berisi perubahan peran.
    $this->user = User::factory()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
    $this->ubah = fn (array $beri = [], array $cabut = []): User => app(ChangeUserRoles::class)->handle($this->user, $beri, $cabut);
});

/** @return list<array{string, string|null, string|null}> kejadian, peran lama, dan peran baru */
function auditPeran(): array
{
    return DB::table('audits')->orderBy('id')->get()->map(fn (object $baris): array => [
        $baris->event, json_decode($baris->old_values, true)['peran'] ?? null, json_decode($baris->new_values, true)['peran'] ?? null,
    ])->all();
}

test('memberi dan mencabut peran mencatat nama lama dan baru tanpa menghilangkan peran lain', function () {
    $pelaku = User::factory()->createQuietly();
    Auth::login($pelaku);

    expect(($this->ubah)([$this->satu])->hasRole('Peran Satu'))->toBeTrue();
    ($this->ubah)([$this->dua]);
    expect($this->user->fresh()->getRoleNames()->all())->toEqualCanonicalizing(['Peran Satu', 'Peran Dua']);
    ($this->ubah)(cabut: [$this->satu]);

    expect($this->user->fresh()->getRoleNames()->all())->toBe(['Peran Dua'])
        ->and(auditPeran())->toBe([
            ['peran_diganti', '', 'Peran Satu'],
            ['peran_diganti', 'Peran Satu', 'Peran Dua, Peran Satu'],
            ['peran_diganti', 'Peran Dua, Peran Satu', 'Peran Dua'],
        ])
        ->and(DB::table('audits')->distinct()->get(['user_id', 'auditable_id', 'auditable_type'])->map(fn (object $b): array => (array) $b)->all())
        ->toBe([['user_id' => $pelaku->id, 'auditable_id' => $this->user->id, 'auditable_type' => User::class]])
        ->and((string) DB::scalar("select string_agg(audits::text, ' ') from audits"))->not->toContain('Siti', 'contoh.test');
});

test('peran yang tidak berubah tidak dicatat', function () {
    $this->user->assignRole($this->satu);
    ($this->ubah)([$this->satu], [$this->dua]);

    expect(auditPeran())->toBe([])->and($this->user->fresh()->getRoleNames()->all())->toBe(['Peran Satu']);
});

test('pelaku tidak bisa mengubah perannya sendiri', function () {
    $this->user->assignRole($this->satu);
    // Objek lain dengan id yang sama, seperti record di halaman panel.
    Auth::login($this->user->fresh());

    expect(fn () => ($this->ubah)([$this->dua]))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->ubah)(cabut: [$this->satu]))->toThrow(AuthorizationException::class)
        ->and($this->user->fresh()->getRoleNames()->all())->toBe(['Peran Satu'])
        ->and(auditPeran())->toBe([]);
});

test('peran lama dibaca setelah baris pengguna dikunci, bukan dari model yang basi', function () {
    $this->user->load('roles');
    User::find($this->user->id)->assignRole($this->satu);
    DB::enableQueryLog();
    ($this->ubah)([$this->dua]);

    expect(DB::getQueryLog()[0]['query'])->toStartWith('select * from "users"')->toEndWith('for no key update')
        ->and(auditPeran())->toBe([['peran_diganti', 'Peran Satu', 'Peran Dua, Peran Satu']]);
});

test('peran batal bila auditnya gagal ditulis', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan auditnya gagal.
    $this->user = User::factory()->createQuietly(['id' => 9971030303030003]);

    expect(fn () => ($this->ubah)([$this->satu]))->toThrow(AuditFailed::class)
        ->and(DB::table('model_has_roles')->count())->toBe(0);
});

test('database hanya menerima izin berbentuk Aksi:Model', function (string $nama, bool $diterima) {
    $simpan = fn () => DB::transaction(fn () => Permission::create(['name' => $nama]));

    $diterima ? expect($simpan()->exists)->toBeTrue() : expect($simpan)->toThrow(QueryException::class, 'permissions_name_check');
})->with([
    ['Update:Role', true], ['ViewAny:LegalEntity', true],
    ['view', false], ['View', false], ['update:Role', false], ['Update:role', false], ['Update:', false], [':Role', false],
    ['Update:Role:Lain', false], ['Update:*', false], ['Update Role', false], [' Update:Role', false], ["Update:Role\n", false], ["view\nUpdate:Role", false],
]);
