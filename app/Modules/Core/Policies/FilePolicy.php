<?php

declare(strict_types=1);

namespace App\Modules\Core\Policies;

use App\Models\User;
use App\Modules\Core\Models\File;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;

/**
 * Meneruskan aksi `view` ke `openFile(User, File)` di policy model pemilik berkas. Yang mengizinkan
 * hanya `true` atau Response yang mengizinkan. Aksi lain tidak ada di sini, jadi ditolak Gate.
 * Internal modul Core.
 */
final readonly class FilePolicy
{
    public function __construct(private Gate $gate) {}

    public function view(User $user, File $file): bool|Response
    {
        $owner = $file->owner_type;

        // Diperiksa sendiri, karena tanpa method itu Gate beralih ke aksi umum bernama sama.
        if (! is_subclass_of($owner, Model::class) || ! is_callable([$this->gate->getPolicyFor($owner), 'openFile'])) {
            return false;
        }

        // Lewat Gate, bukan dipanggil langsung, supaya before() di policy pemilik ikut dijalankan.
        $answer = $this->gate->forUser($user)->raw('openFile', [$owner, $file]);

        return $answer instanceof Response ? $answer : $answer === true;
    }
}
