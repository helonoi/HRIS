<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use App\Modules\Organization\Services\DatabasePositionGrades;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;
use InvalidArgumentException;

/**
 * Membaca golongan jabatan menurut tanggal berlaku. Aturan tanggalnya sama dengan RegulationParameter: yang
 * dipakai adalah tanggal yang tertulis di objek, dan jamnya harus 00:00:00.
 *
 * `null` berarti jabatannya ada, tetapi golongan pertamanya baru berlaku sesudah tanggal itu. Id jabatan yang
 * tidak ada selalu menjadi exception.
 */
#[Bind(DatabasePositionGrades::class)]
interface PositionGrades
{
    /** @throws InvalidArgumentException Jabatan tidak ada, atau tanggal membawa jam selain 00:00:00. */
    public function gradeFor(int $positionId, DateTimeInterface $date): ?PositionGradeEntry;

    /**
     * Memakai satu query, berapa pun jumlah jabatannya.
     *
     * @param  array<int>  $positionIds
     * @return array<int, ?PositionGradeEntry> Berkunci id jabatan. Setiap id yang diminta pasti ada.
     *
     * @throws InvalidArgumentException Salah satu jabatan tidak ada, atau tanggal membawa jam selain 00:00:00.
     */
    public function gradesFor(array $positionIds, DateTimeInterface $date): array;
}
