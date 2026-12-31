<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\Organization\Contracts\EmployeeIdentities;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Membaca status identitas pajak karyawan. Internal modul Payroll, untuk mesin PPh 21.
 *
 * Tanggalnya adalah saat pajak terutang, yaitu saat gaji dibayar atau terutang, mana yang lebih dulu (PMK 168/2023 Pasal 19
 * ayat (1)). Pemanggil yang menentukannya, dan jamnya harus 00:00:00.
 *
 * Unchecked berarti belum ada catatan yang berlaku pada tanggal itu, atau NIK atau NPWP yang disyaratkan statusnya sekarang
 * kosong. Yang dicocokkan hanya catatan yang sampai hari ini belum digantikan catatan lain, karena NIK dan NPWP tidak
 * menyimpan riwayat. Yang sudah digantikan dibaca apa adanya. "Hari ini" juga diberikan pemanggil, seperti di
 * EmployeeAssignments.
 *
 * Statusnya tidak pernah ditebak dari NIK, NPWP, atau kewarganegaraan. Layanan ini tidak memeriksa hak akses dan tidak
 * mencatat akses.
 */
final readonly class TaxIdentityStatuses
{
    public function __construct(private EmployeeIdentities $identities) {}

    /** @throws InvalidArgumentException Karyawan tidak ada, atau tanggal membawa jam selain 00:00:00. */
    public function statusOn(int $employeeId, DateTimeInterface $taxDueOn, DateTimeInterface $today): TaxIdentityStatus
    {
        return $this->statusesOn([$employeeId], $taxDueOn, $today)[$employeeId];
    }

    /**
     * Memakai dua query, berapa pun jumlah karyawannya.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, TaxIdentityStatus> Berkunci id karyawan. Setiap id yang diminta pasti ada.
     *
     * @throws InvalidArgumentException Salah satu karyawan tidak ada, atau tanggal membawa jam selain 00:00:00.
     */
    public function statusesOn(array $employeeIds, DateTimeInterface $taxDueOn, DateTimeInterface $today): array
    {
        [$taxDueDay, $todayDay] = [CalendarDay::of($taxDueOn), CalendarDay::of($today)];

        $history = DB::table('tax_identity_records')
            ->whereNull('voided_at')
            // Tanpa parameter per id, yang jumlahnya dibatasi PostgreSQL.
            ->whereIntegerInRaw('employee_id', $employeeIds)
            ->selectRaw('employee_id, status, effective_from, lead(effective_from) over (partition by employee_id order by effective_from) as replaced_on');
        $recorded = DB::query()->fromSub($history, 'history')
            ->where('effective_from', '<=', $taxDueDay)
            ->where(fn (Builder $query) => $query->whereNull('replaced_on')->orWhere('replaced_on', '>', $taxDueDay))
            ->get(['employee_id', 'status', 'replaced_on'])->keyBy('employee_id');

        $statuses = [];

        foreach ($this->identities->presenceOf($employeeIds) as $id => $identity) {
            $record = $recorded->get($id);
            $status = $record === null ? TaxIdentityStatus::Unchecked : TaxIdentityStatus::from($record->status);
            $isReplaced = $record?->replaced_on !== null && $record->replaced_on <= $todayDay;
            $statuses[$id] = $isReplaced || $status->missingNumber($identity) === null ? $status : TaxIdentityStatus::Unchecked;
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
    public function uncheckedIdsOn(DateTimeInterface $taxDueOn, DateTimeInterface $today): array
    {
        $employeeIds = DB::table('employees')->orderBy('id')->pluck('id')->all();
        $statuses = $this->statusesOn($employeeIds, $taxDueOn, $today);

        return array_values(array_filter($employeeIds, fn (int $id): bool => $statuses[$id] === TaxIdentityStatus::Unchecked));
    }
}
