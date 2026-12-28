<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;

/**
 * Tanpa pilihan "ingat saya", karena cookie-nya membuat sesi baru tanpa meminta kode login dua langkah. Filament hanya
 * membaca isian yang ada di formulir, jadi nilai yang dikirim paksa ikut diabaikan.
 */
final class Login extends BaseLogin
{
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        // Sebelum formulirnya diperiksa, karena aturan `email` menolak spasi di tepinya.
        if (is_string($this->data['email'] ?? null)) {
            $this->data['email'] = User::normalizeEmail($this->data['email']);
        }

        return parent::authenticate();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }
}
