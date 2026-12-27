<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use DateTimeImmutable;

/** Penempatan seorang karyawan yang bekerja pada tanggal yang ditanyakan. Sengaja tanpa nama orang, hanya id. */
final readonly class AssignmentSnapshot
{
    /**
     * @param  int  $assignmentId  Id baris penempatannya, untuk mengenali data yang sudah usang saat menyimpan perubahan.
     * @param  AssignmentStatus  $status  Hanya onboarding atau aktif.
     * @param  int|null  $managerId  Null bila tidak punya atasan, atau atasannya tidak bekerja pada tanggal itu.
     * @param  PositionGradeEntry|null  $grade  Golongan pada tanggal yang ditanyakan. Selama penugasan sementara, ini
     *                                          golongan jabatan asli, bukan golongan $positionId. Null bila belum berlaku.
     * @param  DateTimeImmutable  $effectiveFrom  Mulai berlaku, berjam 00:00:00.
     * @param  DateTimeImmutable|null  $effectiveThrough  Hari terakhir yang masih berlaku, jadi perubahan berikutnya mulai
     *                                                    sehari sesudahnya. Null bila tidak ada perubahan berikutnya.
     */
    public function __construct(
        public int $assignmentId,
        public AssignmentStatus $status,
        public int $legalEntityId,
        public string $legalEntityName,
        public int $branchId,
        public string $branchName,
        public int $departmentId,
        public string $departmentName,
        public int $positionId,
        public string $positionName,
        public ?int $managerId,
        public ?PositionGradeEntry $grade,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveThrough,
    ) {}
}
