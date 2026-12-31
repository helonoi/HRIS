<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use App\Modules\Organization\Services\DatabaseEmployeeIdentities;
use Illuminate\Container\Attributes\Bind;
use InvalidArgumentException;

/**
 * Menjawab apakah NIK dan NPWP karyawan terisi, untuk modul yang tidak boleh membaca nomornya. Terisi tidak berarti valid:
 * tidak ada yang diperiksa ke Dukcapil atau DJP. Layanan ini tidak memeriksa hak akses dan tidak mencatat akses.
 *
 * Jawabannya keadaan saat ini, bukan pada tanggal tertentu, karena NIK dan NPWP tidak menyimpan riwayat.
 */
#[Bind(DatabaseEmployeeIdentities::class)]
interface EmployeeIdentities
{
    /**
     * Memakai satu query, berapa pun jumlah karyawannya.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, IdentityPresence> Berkunci id karyawan. Setiap id yang diminta pasti ada.
     *
     * @throws InvalidArgumentException Salah satu karyawan tidak ada.
     */
    public function presenceOf(array $employeeIds): array;
}
