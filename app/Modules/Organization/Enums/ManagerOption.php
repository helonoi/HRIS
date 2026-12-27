<?php

declare(strict_types=1);

namespace App\Modules\Organization\Enums;

/**
 * Pilihan atasan yang bukan orang, saat menyimpan penempatan. Sengaja dua pilihan yang bernama, bukan null, supaya
 * kolom yang tidak disentuh tidak pernah terbaca sebagai atasan yang dikosongkan. Internal modul Organization.
 */
enum ManagerOption
{
    /** Atasannya disalin dari penempatan yang digantikan. Kosong untuk penempatan pertama. */
    case Unchanged;

    /** Tanpa atasan, misalnya pimpinan puncak. */
    case None;
}
