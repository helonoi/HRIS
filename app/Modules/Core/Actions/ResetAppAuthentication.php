<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\User;
use App\Modules\Core\Enums\AuditEvent;
use App\Modules\Core\Enums\ResetReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mencabut login dua langkah pengguna yang kehilangan HP dan kode pemulihannya. Pemanggil yang memastikan identitas
 * pemohonnya. Internal modul Core.
 *
 * Passwordnya ikut diganti karena dua hal: orang yang tahu password lama tidak bisa memasang perangkatnya sendiri, dan
 * AuthenticateSession memutus semua sesi yang dibuat dengan password lama.
 */
final readonly class ResetAppAuthentication
{
    /**
     * Boleh diulang, misalnya bila password sementaranya hilang sebelum sampai ke pemiliknya.
     *
     * @param  User  $claimedActor  Orang yang mengaku menjalankannya. Perintah artisan tidak bisa membuktikannya.
     * @return string Password sementara. Tidak tersimpan di mana pun selain sebagai hash.
     */
    public function handle(User $user, User $claimedActor, ResetReason $reason): string
    {
        // Tanpa simbol, supaya mudah disalin dan tidak terbaca sebagai format warna di terminal.
        $password = Str::password(20, symbols: false);

        DB::transaction(function () use ($user, $claimedActor, $reason, $password): void {
            $current = User::query()->lock('for no key update')->findOrFail($user->getKey());

            $current->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
            ])->save();

            $current->recordAuditEvent(AuditEvent::AppAuthenticationReset->value, new: [
                'alasan' => $reason->value,
                'pelaku_diakui' => $claimedActor->getKey(),
            ]);
        });

        return $password;
    }
}
