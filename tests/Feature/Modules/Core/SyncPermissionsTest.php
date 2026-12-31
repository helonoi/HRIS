<?php

// Semua pengguna, peran, dan data di sini karangan.

use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Actions\ChangeRolePermissions;
use App\Modules\Core\Console\GrantSystemAdminCommand;
use App\Modules\Core\Console\SyncPermissionsCommand;
use App\Modules\Core\Enums\SystemRole;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as UserLaravel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Models\Audit;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as RolePaket;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;
use Tests\Feature\PeramburUji;
use Tests\Fixtures\ModulFiktif\Contoh\Models\Contoh;

uses(MemakaiModulFiktif::class);

/** Hanya viewAny() dan update() yang boleh menjadi izin. */
final class PolicyIzinUji
{
    use HandlesAuthorization;

    public function __construct(public ?string $catatan = null) {}

    public function __call(string $nama, array $isi): void {}

    public static function buat(User $user): void {}

    public function before(User $user): void {}

    public function after(User $user): void {}

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Contoh');
    }

    public function update(User $user, Contoh $contoh): void {}

    public function deleteAny(): void {}

    protected function bantuan(User $user): void {}
}

final class ResourceUji extends Resource
{
    public static ?string $model = null;
}

beforeEach(function () {
    // Modul fiktif menggantikan app/Modules/, jadi perintah Core tidak terdaftar sendiri.
    array_map(fn (string $perintah) => Artisan::registerCommand(app($perintah)), [SyncPermissionsCommand::class, GrantSystemAdminCommand::class]);
    Gate::policy(Contoh::class, PolicyIzinUji::class);
    $this->tambahResource = function (string $model): void {
        ResourceUji::$model = $model;
        Filament::getPanel('admin')->resources([ResourceUji::class]);
    };
});

it('hanya membuat izin untuk aksi yang bisa memeriksa pengguna, dan aman diulang', function () {
    // Dua resource untuk satu model tidak bertabrakan.
    ($this->tambahResource)(Contoh::class);
    $peran = Role::create(['name' => 'Peran Fiktif']);
    $izin = [
        'ViewAny:Contoh', 'Update:Contoh', 'ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'Delete:Role',
        'ViewAny:User', 'View:User', 'Update:User', 'SwitchAccount:User',
    ];

    expect(Artisan::call('core:sinkron-izin'))->toBe(0)
        ->and(Artisan::output())->toContain('Izin baru: '.implode(', ', $izin).'.')
        ->and(Permission::query()->orderBy('id')->pluck('name')->all())->toBe($izin)
        ->and(DB::table('role_has_permissions')->count())->toBe(0);

    $peran->givePermissionTo('ViewAny:Contoh', Permission::create(['name' => 'View:Lama']));

    expect(Artisan::call('core:sinkron-izin'))->toBe(0)
        ->and(Artisan::output())->toContain('Tidak ada izin baru.')
        ->and([Permission::query()->count(), $peran->permissions()->count()])->toBe([12, 2]);
});

it('tidak membuka halaman baru bagi system admin, dan perubahan izin langsung berlaku', function () {
    Schema::create('uji_modul_contoh', function (Blueprint $table) {
        $table->id();
        $table->string('nama');
    });
    [$admin, $staf] = [User::factory()->withAppAuthentication()->create(), User::factory()->withRole()->withAppAuthentication()->create()];
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);
    Artisan::call('core:sinkron-izin');

    new PeramburUji($this)->masuk($admin)->buka('/admin/contoh')->assertForbidden();
    expect(Role::findByName(SystemRole::SystemAdmin->value)->permissions()->pluck('name')->all())->toEqualCanonicalizing(SystemRole::SystemAdmin->permissions());

    $browser = new PeramburUji($this)->masuk($staf);
    $browser->buka('/admin/contoh')->assertForbidden();

    foreach ([200 => ['grant' => ['ViewAny:Contoh']], 403 => ['revoke' => ['ViewAny:Contoh']]] as $status => $perubahan) {
        Auth::setUser($admin->fresh());
        app(ChangeRolePermissions::class)->handle(Role::findByName('Peran Fiktif'), ...$perubahan);
        $browser->buka('/admin/contoh')->assertStatus($status);
    }
});

it('menolak dua model bernama sama tanpa membuat izin apa pun', function (string $model, string $pemilikNama) {
    ($this->tambahResource)($model);

    expect(fn () => Artisan::call('core:sinkron-izin'))->toThrow(LogicException::class, "dipakai {$pemilikNama} dan {$model},")
        ->and(Permission::query()->count())->toBe(0);
})->with([
    'dua modul' => ['App\Modules\Lain\Models\Contoh', Contoh::class],
    // Izin dengan kedua nama ini sudah dipegang system admin.
    'bernama Role' => [RolePaket::class, Role::class],
    'bernama User' => [UserLaravel::class, User::class],
]);

it('menolak resource yang modelnya tanpa policy', function () {
    ($this->tambahResource)(Audit::class);

    expect(fn () => Artisan::call('core:sinkron-izin'))->toThrow(LogicException::class, ResourceUji::class)
        ->and(Permission::query()->count())->toBe(0);
});

it('membuang cache izin sesudah commit', function () {
    // Permintaan lain yang menyimpan daftar lama, sesudah paket membuang cache di dalam transaksi. Modelnya dibuat
    // dulu, supaya listener paket sudah terpasang dan berjalan lebih dulu.
    new Permission;
    Permission::saved(fn () => Cache::put(config('permission.cache.key'), ['lama'], 30));
    Artisan::call('core:sinkron-izin');

    expect(Cache::has(config('permission.cache.key')))->toBeFalse();
});
