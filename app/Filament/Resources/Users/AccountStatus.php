<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users;

use App\Models\User;
use App\Modules\Organization\Contracts\EmployeeAccounts;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Keadaan akun login. Bila kedua penutupan berlaku, yang tampil OwnerLeft, karena itu tidak bisa dibuka dari sini. */
enum AccountStatus: string implements HasColor, HasLabel
{
    case Open = 'terbuka';
    case Closed = 'ditutup';
    /** Karyawannya keluar atau batal bergabung. */
    case OwnerLeft = 'pemilik_keluar';

    /**
     * Dengan satu query, berapa pun penggunanya.
     *
     * @param  iterable<User>  $users
     * @return array<int, self> Menurut id pengguna.
     */
    public static function of(iterable $users): array
    {
        $closed = [];

        foreach ($users as $user) {
            $closed[$user->id] = $user->closed_at !== null;
        }

        $employed = app(EmployeeAccounts::class)->onlyOpen(User::query()->whereKey(array_keys($closed)), now())->pluck('id')->flip();
        $statuses = [];

        foreach ($closed as $id => $isClosed) {
            $statuses[$id] = match (true) {
                ! $employed->has($id) => self::OwnerLeft,
                $isClosed => self::Closed,
                default => self::Open,
            };
        }

        return $statuses;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => 'Terbuka',
            self::Closed => 'Ditutup',
            self::OwnerLeft => 'Pemilik sudah keluar',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'success',
            self::Closed => 'danger',
            self::OwnerLeft => 'gray',
        };
    }
}
