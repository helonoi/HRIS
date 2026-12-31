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

    /**
     * Bawahan langsung yang bekerja pada tanggal itu. Kosong bila atasannya sendiri tidak bekerja atau tidak ada, karena
     * daftar ini dipakai untuk hak akses.
     *
     * @return list<int> Id karyawan, dari yang terkecil.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function directReportIds(int $managerId, DateTimeInterface $date): array;

    /**
     * Bawahan di semua jenjang, dengan aturan yang sama dan satu query. Rantainya berhenti di orang yang tidak bekerja,
     * dan tetap selesai bila datanya melingkar. $managerId sendiri tidak pernah ada di hasilnya.
     *
     * @return list<int> Id karyawan, dari yang terkecil.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function allReportIds(int $managerId, DateTimeInterface $date): array;

    /**
     * Semua masa kerja, dihitung dari penempatannya. Keluar mengakhiri satu masa kerja, dan masuk lagi memulai yang baru.
     * Yang batal bergabung bukan masa kerja, jadi tidak ada di sini. Yang akan datang ikut ada.
     *
     * @return list<EmploymentPeriod> Dari yang terlama. Hanya yang terakhir yang bisa belum punya tanggal keluar.
     *
     * @throws InvalidArgumentException Karyawan tidak ada.
     */
    public function employmentPeriods(int $employeeId): array;
}
