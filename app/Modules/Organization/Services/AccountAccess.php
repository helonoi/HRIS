<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Core\Contracts\UserAccounts;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/** Mencatat akun yang tertutup atau terbuka karena riwayat penempatan pemiliknya berubah. Internal modul Organization. */
final readonly class AccountAccess
{
    public function __construct(private UserAccounts $accounts) {}

    /**
     * Membungkus semua yang bisa mengubah kapan karyawan berhenti atau mulai bekerja lagi. Perubahan lain tidak dicatat.
     *
     * @template TResult
     *
     * @param  Closure(int|null): TResult  $change  Menerima id akun karyawannya, atau null bila ia tidak punya akun.
     * @return TResult
     */
    public function track(int $employeeId, Closure $change): mixed
    {
        return DB::transaction(function () use ($employeeId, $change): mixed {
            // Kunci yang sama dengan SaveEmployeeAssignment, jadi yang dibaca sesudahnya sudah memuat perubahan orang lain.
            DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');
            // Dikunci, supaya akunnya tidak dilepas atau diganti orang lain di tengahnya.
            $userId = Employee::query()->whereKey($employeeId)->lock('for no key update')->value('user_id');

            if ($userId === null) {
                return $change(null);
            }

            $before = self::switches($employeeId);
            $result = $change($userId);
            $after = self::switches($employeeId);
            $added = array_diff_assoc($after, $before);
            // Yang hanya hilang adalah pembatalan, jadi keadaan sebaliknya berlaku mulai hari itu.
            $changes = $added !== [] ? $added : array_map(fn (bool $open): bool => ! $open, array_diff_assoc($before, $after));

            foreach ($changes as $day => $open) {
                $this->accounts->recordEmployeeAccess($userId, $open, CarbonImmutable::parse($day));
            }

            return $result;
        });
    }

    /** @return array<string, bool> Hari saat aksesnya berganti, dan apakah terbuka mulai hari itu. */
    private static function switches(int $employeeId): array
    {
        $switches = [];
        // Karyawan yang belum punya penempatan tidak tertutup.
        $open = true;

        foreach (EmployeeAssignment::query()->where('employee_id', $employeeId)->whereNull('voided_at')->orderBy('effective_from')->get() as $row) {
            if ($row->status->isWorking() !== $open) {
                $open = ! $open;
                $switches[$row->effective_from->format('Y-m-d')] = $open;
            }
        }

        return $switches;
    }
}
