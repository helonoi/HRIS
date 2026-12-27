<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use App\Modules\Organization\Services\DatabaseEmployeeAssignments;
use DateTimeInterface;
use Illuminate\Container\Attributes\Bind;
use InvalidArgumentException;

/**
 * Membaca penempatan karyawan menurut tanggal berlaku. Aturan tanggalnya sama dengan PositionGrades: yang dipakai
 * adalah tanggal yang tertulis di objek, dan jamnya harus 00:00:00. "Hari ini" dihitung pemanggil dari zona waktu cabang.
 *
 * Bekerja berarti berstatus onboarding atau aktif. Layanan ini tidak memeriksa hak akses dan tidak mencatat akses.
 */
#[Bind(DatabaseEmployeeAssignments::class)]
interface EmployeeAssignments
{
    /**
     * Null bila karyawannya ada, tetapi tidak bekerja pada tanggal itu.
     *
     * @throws InvalidArgumentException Karyawan tidak ada, atau tanggal membawa jam selain 00:00:00.
     */
    public function on(int $employeeId, DateTimeInterface $date): ?AssignmentSnapshot;

    /**
     * Memakai satu query, berapa pun jumlah karyawannya.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, ?AssignmentSnapshot> Berkunci id karyawan. Setiap id yang diminta pasti ada.
     *
     * @throws InvalidArgumentException Salah satu karyawan tidak ada, atau tanggal membawa jam selain 00:00:00.
     */
    public function forMany(array $employeeIds, DateTimeInterface $date): array;
}
