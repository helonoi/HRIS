<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\User;
use App\Modules\Core\Enums\SystemRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Menunjuk system admin, dan mengembalikan izin peran itu ke daftar di SystemRole. Internal modul Core. */
final readonly class GrantSystemAdmin
{
    public function __construct(private ChangeUserRoles $changeUserRoles, private PermissionRegistrar $registrar) {}

    /** @throws ModelNotFoundException Email tidak terdaftar. Belum ada yang diubah. */
    public function handle(string $email): void
    {
        $user = User::query()->where('email', User::normalizeEmail($email))->firstOrFail();

        DB::transaction(function () use ($user): void {
            // Paket membuang cache izin di dalam transaksi. Permintaan lain masih bisa membaca izin lama sesudahnya,
            // lalu menyimpannya lagi selama 24 jam.
            DB::afterCommit(fn () => $this->registrar->forgetCachedPermissions());

            // Tidak lewat findOrCreate() dan syncPermissions(), yang mengisi cache dengan data yang belum di-commit.
            $guard = Guard::getDefaultName(User::class);
            $role = Role::query()->firstOrCreate(['name' => SystemRole::SystemAdmin->value, 'guard_name' => $guard]);
            $role->permissions()->sync(array_map(
                fn (string $name): int|string => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard])->id,
                SystemRole::SystemAdmin->permissions(),
            ));

            $this->changeUserRoles->handle($user, grant: [$role]);
        });
    }
}
