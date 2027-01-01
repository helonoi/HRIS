<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use DateTimeInterface;

/** Satu data yang punya masa simpan. Hanya id dan tanggalnya, tanpa isi datanya. */
final readonly class RetainedRecord
{
    /**
     * @param  ?int  $userId  Null bila karyawannya tidak punya akun login.
     * @param  DateTimeInterface  $startsOn  Awal masa simpan, berjam 00:00:00.
     */
    public function __construct(
        public int $id,
        public int $employeeId,
        public ?int $userId,
        public DateTimeInterface $startsOn,
    ) {}
}
