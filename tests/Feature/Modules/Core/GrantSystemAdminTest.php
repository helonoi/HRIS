<?php

// Nama dan email di sini karangan.

use App\Models\User;
use App\Modules\Core\Enums\SystemRole;
use App\Modules\Core\Listeners\RejectUnauditedRoleCommands;
use App\Modules\Core\Listeners\TrackArtisanCommand;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Laravel mematikan event perintah artisan selama tes. Di server event itu selalu menyala.
uses(WithConsoleEvents::class);

const IZIN_SYSTEM_ADMIN = [
    'Create:Role', 'Delete:Role', 'SwitchAccount:User', 'Update:Role', 'Update:User', 'View:Role', 'View:User', 'ViewAny:Role', 'ViewAny:User',
];

beforeEach(function () {
    $this->user = User::factory()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
});

test('perintah memberi peran dengan izin yang tepat, dan aman dijalankan dua kali', function () {
    expect(Artisan::call('core:beri-system-admin', ['email' => ' SITI@Contoh.test ']))->toBe(0);
    $role = Role::query()->sole();
    // Izin yang ditambah dan yang hilang sama-sama dikembalikan.
    $role->syncPermissions(Permission::create(['name' => 'View:Employee']), 'View:Role');
    expect(Artisan::call('core:beri-system-admin', ['email' => 'siti@contoh.test']))->toBe(0)
        ->and(Artisan::output())->not->toContain('contoh.test', 'Siti');

    $audits = DB::table('audits')->orderBy('id')->get();
    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())->toBe(IZIN_SYSTEM_ADMIN)
        ->and($this->user->fresh()->getRoleNames()->all())->toBe([$role->name])
        ->and($audits->map(fn (object $audit): array => [$audit->event, json_decode($audit->old_values, true), json_decode($audit->new_values, true)])->all())->toBe([
            ['created', [], ['name' => SystemRole::SystemAdmin->value, 'guard_name' => 'web']],
            ['izin_peran_diganti', ['izin_dicabut' => ''], ['izin_ditambah' => implode(', ', IZIN_SYSTEM_ADMIN)]],
            ['peran_diganti', ['peran' => ''], ['peran' => SystemRole::SystemAdmin->value]],
            ['izin_peran_diganti', ['izin_dicabut' => 'View:Employee'], ['izin_ditambah' => implode(', ', array_values(array_diff(IZIN_SYSTEM_ADMIN, ['View:Role'])))]],
        ])
        ->and($audits->map(fn (object $audit): array => [$audit->context, $audit->user_id])->unique()->all())->toBe([['core:beri-system-admin', null]]);
});

test('email yang tidak terdaftar gagal tanpa perubahan', function () {
    expect(Artisan::call('core:beri-system-admin', ['email' => 'budi@contoh.test']))->toBe(1)
        ->and(Artisan::output())->toContain('tidak terdaftar')->not->toContain('budi', 'contoh.test')
        ->and([Role::count(), Permission::count(), DB::table('audits')->count()])->toBe([0, 0, 0]);
});

test('izin yang dicabut tidak bertahan di cache Redis walau disimpan lagi sebelum commit', function () {
    config(['cache.default' => 'redis', 'permission.cache.key' => $kunci = 'uji:'.Str::uuid()]);
    app(PermissionRegistrar::class)->initializeCache();
    Artisan::call('core:beri-system-admin', ['email' => 'siti@contoh.test']);
    Role::query()->sole()->givePermissionTo(Permission::create(['name' => 'View:Employee']));

    try {
        expect($this->user->fresh()->can('View:Employee'))->toBeTrue();
        $lama = Cache::store('redis')->get($kunci);
        // Permintaan lain yang masih melihat data lama, sesaat sebelum commit.
        DB::listen(fn (QueryExecuted $query) => str_starts_with($query->sql, 'insert into "audits"') && Cache::store('redis')->put($kunci, $lama, 30));
        Artisan::call('core:beri-system-admin', ['email' => User::factory()->create()->email]);
        app(PermissionRegistrar::class)->clearPermissionsCollection();

        expect($lama)->not->toBeEmpty()
            ->and($this->user->fresh()->can('View:Employee'))->toBeFalse()
            ->and($this->user->fresh()->can('Update:User'))->toBeTrue();
    } finally {
        Cache::store('redis')->forget($kunci);
    }
});

test('perintah bawaan paket yang memberi peran tanpa audit ditolak', function (string $perintah) {
    // Lewat jalur terminal, karena Artisan::call() tidak menerima nama yang disingkat.
    Exceptions::fake();
    $status = app(Kernel::class)->handle(new StringInput($perintah), $keluaran = new BufferedOutput);

    expect($status)->toBe(1)->and($keluaran->fetch())->toContain('core:beri-system-admin')
        ->and([Role::count(), Permission::count(), DB::table('model_has_roles')->count()])->toBe([0, 0, 0]);
})->with([
    'permission:assign-role Uji 1', 'permission:create-role Uji', 'permission:create-permission Update:Role',
    'disingkat' => 'permission:assign Uji 1', 'disingkat sekali' => 'perm:create-r Uji',
]);

test('perintah paket yang hanya membaca atau membuang cache tetap jalan', function (string $perintah) {
    expect(Artisan::call($perintah))->toBe(0);
})->with(['permission:show', 'permission:cache-reset']);

test('konteks audit tetap benar saat perintah di dalamnya ditolak', function (array $urutan) {
    // Laravel menemukan listener menurut urutan file di disk, yang bisa berbeda di setiap mesin.
    Event::forget(CommandStarting::class);
    array_map(fn (string $listener) => Event::listen(CommandStarting::class, $listener), $urutan);
    Artisan::command('uji:luar', function (): void {
        rescue(fn () => Artisan::call('permission:create-role Uji'), report: false);
        test()->user->recordAuditEvent('diperiksa');
    });
    Artisan::call('uji:luar');

    expect(DB::table('audits')->sole()->context)->toBe('uji:luar');
})->with([
    'penolak dulu' => [[RejectUnauditedRoleCommands::class, TrackArtisanCommand::class]],
    'pencatat dulu' => [[TrackArtisanCommand::class, RejectUnauditedRoleCommands::class]],
]);
