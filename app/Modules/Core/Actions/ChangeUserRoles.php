<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\User;
use App\Modules\Core\Enums\AuditEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Satu-satunya jalan mengubah peran pengguna. assignRole(), removeRole(), dan syncRoles() milik paket tidak
 * meninggalkan catatan audit. Internal modul Core.
 */
final readonly class ChangeUserRoles
{
    /**
     * Peran yang tidak disebut tidak berubah. Pelakunya pengguna yang sedang login, sama seperti yang dicatat
     * AuditWriter, atau tidak ada bila dari perintah artisan.
     *
     * @param  list<Role>  $grant
     * @param  list<Role>  $revoke
     * @return User Pengguna yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws AuthorizationException Pelaku mengubah perannya sendiri.
     */
    public function handle(User $user, array $grant = [], array $revoke = []): User
    {
        if ($user->is(Auth::user())) {
            throw new AuthorizationException('Anda tidak bisa mengubah peran Anda sendiri.');
        }

        return DB::transaction(function () use ($user, $grant, $revoke): User {
            // Perubahan lain untuk pengguna ini menunggu di sini, supaya peran lama yang dicatat pasti benar.
            $current = User::query()->lock('for no key update')->findOrFail($user->getKey());

            $old = $this->roleNames($current);
            $current->removeRole($revoke)->assignRole($grant);
            $new = $this->roleNames($current);

            if ($old !== $new) {
                // Teks, karena daftar (array) selalu disamarkan AuditMask.
                $current->recordAuditEvent(AuditEvent::RolesChanged->value, ['peran' => implode(', ', $old)], ['peran' => implode(', ', $new)]);
            }

            return $current;
        });
    }

    /** @return list<string> */
    private function roleNames(User $user): array
    {
        return array_values($user->roles()->orderBy('name')->pluck('name')->all());
    }
}
