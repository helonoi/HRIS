<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Enums\AuditEvent;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * AuditsSafely untuk pengguna. Perubahan password, rahasia login dua langkah, dan kode pemulihan dicatat
 * sebagai AuditEvent tanpa nilai. Kolomnya sendiri harus ada di `$auditExclude`.
 *
 * Kejadiannya dikenali dari perubahan kolom, jadi tercatat dari jalur mana pun yang menyimpan model.
 *
 * @phpstan-require-implements Authenticatable
 * @phpstan-require-implements HasAppAuthentication
 * @phpstan-require-implements HasAppAuthenticationRecovery
 */
trait AuditsCredentials
{
    use AuditsSafely;

    /**
     * @param  list<string>  $written
     * @return list<AuditEvent>
     */
    protected function auditEventsFor(string $event, array $written): array
    {
        $password = $this->getAuthPasswordName();

        return array_values(array_filter([
            // Pengguna baru selalu punya password, jadi `created` sudah cukup.
            $event !== 'created' && in_array($password, $written, true) ? $this->passwordEvent($password) : null,
            in_array('app_authentication_secret', $written, true) ? $this->appAuthenticationEvent($event) : null,
            in_array('app_authentication_recovery_codes', $written, true) ? $this->recoveryCodesEvent($event) : null,
        ]));
    }

    /**
     * Dari kolomnya saja, hash ulang tidak bisa dibedakan dari pergantian password. Yang membedakan:
     * SessionGuard menyimpan objek yang baru saja ia periksa passwordnya, dan hash lamanya memang sudah
     * usang. Setelah login berhasil, hash objek itu selalu baru.
     */
    private function passwordEvent(string $column): AuditEvent
    {
        /** @var Guard $guard Guard lain, misalnya untuk token API, tidak menyimpan percobaan login. */
        $guard = Auth::guard();
        $isLoggingIn = $guard instanceof SessionGuard && $guard->getLastAttempted() === $this;

        return $isLoggingIn && Hash::needsRehash((string) $this->getRawOriginal($column))
            ? AuditEvent::PasswordRehashed
            : AuditEvent::PasswordChanged;
    }

    private function appAuthenticationEvent(string $event): ?AuditEvent
    {
        if (filled($this->getAppAuthenticationSecret())) {
            return AuditEvent::AppAuthenticationInstalled;
        }

        return $event === 'created' ? null : AuditEvent::AppAuthenticationRemoved;
    }

    private function recoveryCodesEvent(string $event): ?AuditEvent
    {
        $codes = $this->getAppAuthenticationRecoveryCodes();

        if (is_array($codes)) {
            $before = $this->getOriginal('app_authentication_recovery_codes') ?? [];

            // Filament menyimpan kode sebagai hash, dan memakai satu kode berarti membuang hash-nya dari daftar.
            if (count($codes) < count($before) && array_diff($codes, $before) === []) {
                return AuditEvent::RecoveryCodeUsed;
            }
        }

        if (filled($codes)) {
            return AuditEvent::RecoveryCodesCreated;
        }

        // Filament mencabut rahasianya lebih dulu, lalu kodenya. Keduanya sudah tercatat sebagai satu pencabutan.
        $isRemoved = array_key_exists('app_authentication_secret', $this->attributes) && $this->attributes['app_authentication_secret'] === null;

        return $event === 'created' || $isRemoved ? null : AuditEvent::RecoveryCodesRemoved;
    }
}
