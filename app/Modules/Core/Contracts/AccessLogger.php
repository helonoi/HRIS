<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Models\User;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Exceptions\AccessLogFailed;
use App\Modules\Core\Services\DatabaseAccessLogger;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Mencatat siapa membuka, mengekspor, atau mengunduh data pribadi. */
#[Bind(DatabaseAccessLogger::class)]
interface AccessLogger
{
    /**
     * Panggil sebelum datanya dikirim, dan biarkan exception-nya lewat: akses yang gagal dicatat
     * tidak boleh berlanjut.
     *
     * Panggil di luar transaksi database pemanggil. Bila dipanggil di dalamnya lalu transaksi itu
     * batal, catatannya ikut hilang padahal datanya mungkin sudah terkirim.
     *
     * IP dan user agent diambil dari request HTTP yang sedang dilayani, atau `null` bila tidak ada.
     *
     * @param  User  $actor  Disebut eksplisit, supaya bisa dipakai dari job antrean.
     * @param  Model|class-string<Model>  $subject  Model yang datanya dibuka, atau nama class model
     *                                              untuk daftar yang memuat banyak orang.
     *
     * @throws InvalidArgumentException Subjek bukan model, atau model pelaku atau subjek belum
     *                                  tersimpan atau id-nya bukan bilangan bulat.
     * @throws AccessLogFailed Database menolak catatannya.
     */
    public function record(User $actor, AccessAction $action, Model|string $subject): void;
}
