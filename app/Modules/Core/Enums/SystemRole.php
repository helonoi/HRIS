<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

/** Peran yang dibuat aplikasi sendiri. Peran lain dibuat lewat panel. Nilainya disimpan di `roles.name`. */
enum SystemRole: string
{
    case SystemAdmin = 'System Admin';

    /**
     * Ditulis satu per satu, supaya izin untuk halaman baru tidak ikut diberikan dengan sendirinya.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::SystemAdmin => [
                'ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'Delete:Role',
                'ViewAny:User', 'View:User', 'Update:User', 'SwitchAccount:User',
            ],
        };
    }
}
