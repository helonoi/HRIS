<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Enums\SystemRole;
use App\Modules\Core\Services\RolePermissionWriter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;

/** Menunjuk system admin, dan mengembalikan izin peran itu ke daftar di SystemRole. Internal modul Core. */
final readonly class GrantSystemAdmin
{
    public function __construct(private ChangeUserRoles $changeUserRoles, private RolePermissionWriter $writer) {}

    /** @throws ModelNotFoundException Email tidak terdaftar. Belum ada yang diubah. */
    public function handle(string $email): void
    {
        $user = User::query()->where('email', User::normalizeEmail($email))->firstOrFail();

        DB::transaction(function () use ($user): void {
            $guard = Guard::getDefaultName(User::class);
            $permissions = SystemRole::SystemAdmin->permissions();

            // Tidak lewat findOrCreate(), yang mengisi cache dengan data yang belum di-commit.
            foreach ($permissions as $name) {
                Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard]);
            }

            $role = $this->writer->write(
                Role::query()->firstOrCreate(['name' => SystemRole::SystemAdmin->value, 'guard_name' => $guard]),
                grant: $permissions,
                revoke: array_values(Permission::query()->where('guard_name', $guard)->whereNotIn('name', $permissions)->pluck('name')->all()),
            );

            $this->changeUserRoles->handle($user, grant: [$role]);
        });
    }
}
