<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\Organization\Contracts\EmployeeIdentities;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Membaca status identitas pajak karyawan. Internal modul Payroll, untuk mesin PPh 21.
 *
 * Tanggalnya adalah saat pajak terutang, yaitu saat gaji dibayar atau terutang, mana yang lebih dulu (PMK 168/2023 Pasal 19
 * ayat (1)). Pemanggil yang menentukannya, dan jamnya harus 00:00:00.
 *
 * Unchecked berarti belum ada catatan yang berlaku pada tanggal itu, atau NIK atau NPWP yang disyaratkan statusnya sekarang
 * kosong. Statusnya tidak pernah ditebak dari NIK, NPWP, atau kewarganegaraan. Layanan ini tidak memeriksa hak akses dan
 * tidak mencatat akses.
 */
final readonly class TaxIdentityStatuses
{
    public function __construct(private EmployeeIdentities $identities) {}

    /** @throws InvalidArgumentException Karyawan tidak ada, atau tanggal membawa jam selain 00:00:00. */
    public function statusOn(int $employeeId, DateTimeInterface $taxDueOn): TaxIdentityStatus
    {
        return $this->statusesOn([$employeeId], $taxDueOn)[$employeeId];
    }

    /**
     * Memakai dua query, berapa pun jumlah karyawannya.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, TaxIdentityStatus> Berkunci id karyawan. Setiap id yang diminta pasti ada.
     *
     * @throws InvalidArgumentException Salah satu karyawan tidak ada, atau tanggal membawa jam selain 00:00:00.
     */
    public function statusesOn(array $employeeIds, DateTimeInterface $taxDueOn): array
    {
        $recorded = DB::table('tax_identity_records')
            ->whereNull('voided_at')->where('effective_from', '<=', CalendarDay::of($taxDueOn))
            // Tanpa parameter per id, yang jumlahnya dibatasi PostgreSQL.
            ->whereIntegerInRaw('employee_id', $employeeIds)
            ->distinct('employee_id')->orderBy('employee_id')->orderByDesc('effective_from')
            ->pluck('status', 'employee_id');

        $statuses = [];

        foreach ($this->identities->presenceOf($employeeIds) as $id => $identity) {
            $status = isset($recorded[$id]) ? TaxIdentityStatus::from($recorded[$id]) : TaxIdentityStatus::Unchecked;
            $statuses[$id] = $status->missingNumber($identity) === null ? $status : TaxIdentityStatus::Unchecked;
        }

        return $statuses;
    }

    /**
     * Karyawan yang masih harus diperiksa HR sebelum pajak pada tanggal itu dihitung. Semua karyawan diperiksa, juga yang
     * sudah keluar, karena gaji terakhirnya bisa terutang sesudah ia keluar. Pemanggil yang menyaring siapa yang digaji.
     *
     * @return list<int> Id karyawan, dari yang terkecil.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function uncheckedIdsOn(DateTimeInterface $taxDueOn): array
    {
        $employeeIds = DB::table('employees')->orderBy('id')->pluck('id')->all();
        $statuses = $this->statusesOn($employeeIds, $taxDueOn);

        return array_values(array_filter($employeeIds, fn (int $id): bool => $statuses[$id] === TaxIdentityStatus::Unchecked));
    }
}
