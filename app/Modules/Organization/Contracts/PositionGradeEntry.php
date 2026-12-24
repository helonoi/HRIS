<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use DateTimeImmutable;

/** Golongan sebuah jabatan pada tanggal yang ditanyakan. */
final readonly class PositionGradeEntry
{
    /**
     * @param  int  $rank  Yang lebih besar berarti golongan lebih tinggi.
     * @param  DateTimeImmutable  $effectiveFrom  Mulai berlaku, berjam 00:00:00.
     */
    public function __construct(
        public int $jobGradeId,
        public string $name,
        public int $rank,
        public DateTimeImmutable $effectiveFrom,
    ) {}
}
