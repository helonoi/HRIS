<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

/** Status kerja karyawan. Nilainya disimpan di `employee_assignments.status` dan dijaga CHECK di database. */
enum AssignmentStatus: string
{
    case Onboarding = 'onboarding';

    case Active = 'active';

    /** Berlaku mulai sehari setelah hari terakhir kerja. */
    case Exited = 'exited';

    /** Mundur sebelum hari pertama, jadi tidak terhitung sebagai karyawan keluar. */
    case DidNotJoin = 'did_not_join';

    public function isWorking(): bool
    {
        return $this === self::Onboarding || $this === self::Active;
    }

    public function label(): string
    {
        return match ($this) {
            self::Onboarding => 'Onboarding',
            self::Active => 'Aktif',
            self::Exited => 'Keluar',
            self::DidNotJoin => 'Batal bergabung',
        };
    }
}
