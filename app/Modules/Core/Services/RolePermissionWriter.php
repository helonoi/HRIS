<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\Role;
use App\Modules\Core\Enums\AuditEvent;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Menyimpan dan mencatat izin peran, tanpa memeriksa pelakunya. Internal modul Core. */
final readonly class RolePermissionWriter
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /**
     * @param  list<string>  $grant
     * @param  list<string>  $revoke
     * @return Role Peran yang dibaca ulang.
     *
     * @throws PermissionDoesNotExist Ada izin yang belum terdaftar. Belum ada yang diubah.
     */
    public function write(Role $role, array $grant, array $revoke): Role
    {
        return DB::transaction(function () use ($role, $grant, $revoke): Role {
            // Perubahan lain untuk peran ini menunggu di sini, supaya izin lama yang dicatat pasti benar.
            $current = Role::query()->lock('for no key update')->findOrFail($role->getKey());

            // Tidak lewat findByName() dan syncPermissions(), yang mengisi cache dengan data yang belum di-commit.
            $names = [...$grant, ...$revoke];
            $registered = Permission::query()->where('guard_name', $current->guard_name)->whereIn('name', $names)->pluck('id', 'name');

            if (($unknown = array_diff($names, $registered->keys()->all())) !== []) {
                throw PermissionDoesNotExist::create(implode(', ', $unknown), $current->guard_name);
            }

            $old = $current->permissions()->pluck('id', 'name');
            $new = $old->except($revoke)->union($registered->only($grant));
            $revoked = $old->diffKeys($new)->keys()->sort()->implode(', ');
            $granted = $new->diffKeys($old)->keys()->sort()->implode(', ');

            if ($revoked !== '' || $granted !== '') {
                $current->permissions()->sync($new->values());
                // Teks, karena daftar (array) selalu disamarkan AuditMask.
                $current->recordAuditEvent(AuditEvent::RolePermissionsChanged->value, ['izin_dicabut' => $revoked], ['izin_ditambah' => $granted]);
                // Bila dibuang di dalam transaksi, permintaan lain masih bisa membaca izin lama lalu menyimpannya
                // lagi selama 24 jam.
                DB::afterCommit(fn () => $this->registrar->forgetCachedPermissions());
            }

            return $current;
        });
    }
}
