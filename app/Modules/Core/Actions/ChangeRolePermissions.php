<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\Role;
use App\Modules\Core\Services\RolePermissionWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Mengubah izin peran atas nama pengguna yang login. givePermissionTo() dan sejenisnya milik paket tidak
 * meninggalkan catatan audit. Internal modul Core.
 */
final readonly class ChangeRolePermissions
{
    public function __construct(private RolePermissionWriter $writer) {}

    /**
     * Izin yang tidak disebut tidak berubah, supaya dua orang yang mengubah peran yang sama tidak saling menimpa.
     *
     * @param  list<string>  $grant  nama izin, misalnya `Update:Role`
     * @param  list<string>  $revoke
     * @return Role Peran yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws AuthorizationException Ditolak RolePolicy, atau tidak ada pengguna yang login.
     * @throws PermissionDoesNotExist Ada izin yang belum terdaftar. Belum ada yang diubah.
     */
    public function handle(Role $role, array $grant = [], array $revoke = []): Role
    {
        return DB::transaction(function () use ($role, $grant, $revoke): Role {
            // Nama di model yang diterima bisa sudah diganti, jadi yang diperiksa isi database.
            $current = Role::query()->lock('for no key update')->findOrFail($role->getKey());
            Gate::authorize('update', $current);

            return $this->writer->write($current, $grant, $revoke);
        });
    }
}
