<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;

/**
 * Memuat pengguna untuk login, sesi, dan cookie "ingat saya". Akun yang ditutup dianggap tidak ada, sehingga
 * pemiliknya langsung menjadi tamu di halaman mana pun. Dipasang di config/auth.php lewat driver `open-accounts`.
 *
 * Tidak berlaku untuk pengguna yang dimuat dengan cara lain, misalnya `User::find()` atau token API.
 */
final class OpenAccountProvider extends EloquentUserProvider
{
    /** Semua pencarian pengguna di class induknya melewati method ini. */
    protected function newModelQuery($model = null): Builder
    {
        return parent::newModelQuery($model)->whereNull('closed_at');
    }
}
