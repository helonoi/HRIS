<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // Kedua trait mengenkripsi kolomnya dengan APP_KEY, bukan PII_KEY, dan menambahkannya ke $hidden.
    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;

    /** Semua pengguna boleh masuk. Pembatasan menurut peran dikerjakan di #17. */
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * Pencarian memakai where('email', ...) harus melewati ini juga. Hanya huruf ASCII yang dikecilkan, karena
     * mb_strtolower() mengubah huruf seperti U+212A menjadi `k` biasa, yaitu alamat milik orang lain.
     */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $email): ?string => $email === null ? null : self::normalizeEmail($email));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
