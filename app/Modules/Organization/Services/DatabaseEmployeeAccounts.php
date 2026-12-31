<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Contracts\EmployeeAccounts;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Internal modul Organization; pemanggil memakai EmployeeAccounts. */
final readonly class DatabaseEmployeeAccounts implements EmployeeAccounts
{
    public function onlyOpen(Builder $users, DateTimeInterface $at): Builder
    {
        $placements = DB::table('employee_assignments as own')->leftJoin('branches', 'branches.id', 'own.branch_id')
            ->whereColumn('own.employee_id', 'employees.id')->whereNull('own.voided_at')
            ->select(['own.status', 'own.effective_from'])
            ->selectRaw('own.effective_from::timestamp at time zone
                coalesce(branches.time_zone, lag(branches.time_zone) over (order by own.effective_from), ?) as starts_at', [BranchTimeZone::Jayapura->value]);
        // Status diperiksa sesudah baris terakhirnya dipilih, supaya yang sudah masuk lagi tidak dianggap masih keluar.
        $latest = DB::query()->fromSub($placements, 'placement')
            ->where('starts_at', '<=', $at->format('Y-m-d H:i:s.uP'))->orderByDesc('effective_from')->limit(1);

        return $users->whereNotExists(DB::table('employees')->joinLateral($latest, 'latest')
            ->whereColumn('employees.user_id', 'users.id')
            ->whereIn('latest.status', [AssignmentStatus::Exited, AssignmentStatus::DidNotJoin]));
    }
}
