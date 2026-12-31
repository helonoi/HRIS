<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use DateTimeImmutable;

/** Satu masa kerja: hari-hari seorang karyawan bekerja tanpa terputus. Tanggalnya berjam 00:00:00. */
final readonly class EmploymentPeriod
{
    /**
     * @param  DateTimeImmutable  $joinedOn  Hari pertama bekerja, yaitu saat onboarding mulai.
     * @param  DateTimeImmutable|null  $activeFrom  Hari pertama berstatus aktif. Null bila belum, atau keluar selama onboarding.
     * @param  DateTimeImmutable|null  $lastWorkingDay  Hari terakhir yang masih bekerja. Null bila belum ada tanggal keluar.
     */
    public function __construct(
        public DateTimeImmutable $joinedOn,
        public ?DateTimeImmutable $activeFrom,
        public ?DateTimeImmutable $lastWorkingDay,
    ) {}
}
