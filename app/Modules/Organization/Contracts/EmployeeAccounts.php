<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use App\Modules\Organization\Services\DatabaseEmployeeAccounts;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Akun login karyawan, menurut riwayat penempatannya. */
#[Bind(DatabaseEmployeeAccounts::class)]
interface EmployeeAccounts
{
    /**
     * Membuang akun milik karyawan yang sudah keluar atau batal bergabung pada saat itu. Akun tanpa karyawan, dan milik
     * karyawan yang belum punya penempatan, tetap ada.
     *
     * Setiap perubahan berlaku mulai pukul 00.00 di zona waktu cabangnya. Keluar dan batal bergabung tidak punya cabang,
     * jadi memakai cabang penempatan sebelumnya. Bila itu pun tidak ada, memakai WIT, yang paling awal berganti hari.
     *
     * @template TUser of Model
     *
     * @param  Builder<TUser>  $users  Query ke tabel `users`.
     * @return Builder<TUser>
     */
    public function onlyOpen(Builder $users, DateTimeInterface $at): Builder;
}
