<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Schema;

/**
 * Tanpa pilihan "ingat saya", karena cookie-nya membuat sesi baru tanpa meminta kode login dua langkah. Filament hanya
 * membaca isian yang ada di formulir, jadi nilai yang dikirim paksa ikut diabaikan.
 */
final class Login extends BaseLogin
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }
}
