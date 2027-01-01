<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Menutup akun login saat itu juga, atau membukanya lagi. Sesi yang terbuka ditolak OpenAccountProvider di permintaan
 * berikutnya. Perannya tidak berubah, dan catatan auditnya ditulis model User. Internal modul Core.
 */
final readonly class SwitchAccount
{
    /** @return bool False bila akunnya memang sudah begitu, jadi tidak ada yang diubah. */
    public function handle(User $user, bool $open): bool
    {
        return DB::transaction(function () use ($user, $open): bool {
            // Dibaca ulang dan dikunci, supaya dua perintah bersamaan tidak menggeser waktu tutupnya.
            $current = User::query()->lock('for no key update')->findOrFail($user->getKey());

            if (($current->closed_at === null) === $open) {
                return false;
            }

            return $current->forceFill(['closed_at' => $open ? null : now()])->save();
        });
    }
}
