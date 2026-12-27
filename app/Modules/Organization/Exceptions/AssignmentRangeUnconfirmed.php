<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Perubahan penempatan belum disimpan, karena rentang tanggalnya berbeda dari yang dikonfirmasi pengguna. Halaman
 * menanyakan rentang di sini, lalu menyimpan lagi dengan hari terakhir ini. Pesannya boleh ditampilkan ke pengguna.
 * Internal modul Organization.
 */
final class AssignmentRangeUnconfirmed extends RuntimeException
{
    /**
     * @param  CarbonImmutable  $effectiveFrom  Mulai berlaku, berjam 00:00:00.
     * @param  CarbonImmutable|null  $effectiveThrough  Hari terakhir yang masih berlaku. Null bila tanpa batas akhir.
     */
    public function __construct(public readonly CarbonImmutable $effectiveFrom, public readonly ?CarbonImmutable $effectiveThrough)
    {
        $through = $effectiveThrough === null
            ? 'dan seterusnya, karena tidak ada perubahan berikutnya'
            : 'sampai '.$effectiveThrough->translatedFormat('j F Y').' saja, karena sesudah itu sudah ada perubahan lain';

        parent::__construct('Perubahan ini berlaku mulai '.$effectiveFrom->translatedFormat('j F Y')." {$through}. Konfirmasi tanggalnya, lalu simpan lagi.");
    }
}
