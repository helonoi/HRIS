<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Models\User;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Menentukan karyawan mana yang terlihat oleh sebuah akun. Pemegang izin `ViewAll:Employee` melihat semuanya. Selain itu
 * hanya bawahannya di semua jenjang yang bekerja hari ini, tanpa dirinya sendiri. Internal modul Organization.
 */
final readonly class EmployeeDirectory
{
    public function __construct(private EmployeeAssignments $assignments) {}

    /**
     * Nama, nomor induk, dan penempatan yang berlaku pada $date, satu baris per karyawan. Kolom lain di `employees` sengaja
     * tidak dibaca, jadi nomor identitas tidak pernah sampai ke daftar. Yang belum punya penempatan berlaku tetap ada.
     *
     * @param  CarbonImmutable|null  $date  Null berarti hari ini. Siapa yang terlihat selalu menurut hari ini.
     * @return Builder<Employee>
     */
    public function listFor(User $user, ?CarbonImmutable $date = null): Builder
    {
        // Status tidak disaring, supaya yang sudah keluar tetap terlihat keluar dan tidak kembali ke penempatan lamanya.
        $latest = DB::table('employee_assignments')->whereColumn('employee_id', 'employees.id')->whereNull('voided_at')
            ->where('effective_from', '<=', EffectiveDate::day($date ?? EffectiveDate::today()))->orderByDesc('effective_from')->limit(1);
        $rows = DB::table('employees')->leftJoinLateral($latest, 'placement')
            ->leftJoin('legal_entities', 'legal_entities.id', 'placement.legal_entity_id')
            ->leftJoin('branches', 'branches.id', 'placement.branch_id')
            ->leftJoin('departments', 'departments.id', 'placement.department_id')
            ->leftJoin('positions', 'positions.id', 'placement.position_id')
            ->select([
                'employees.id', 'employees.employee_number', 'employees.name', 'placement.status', 'placement.legal_entity_id',
                'placement.branch_id', 'placement.department_id', 'placement.position_id', 'legal_entities.name as legal_entity_name',
                'branches.name as branch_name', 'departments.name as department_name', 'positions.name as position_name',
            ]);

        // Dibungkus sebagai `employees`, supaya semua kolomnya bisa dicari, disaring, dan diurutkan tanpa nama ganda.
        $employees = Employee::query()->fromSub($rows, 'employees');

        return $user->can('viewAll', Employee::class) ? $employees
            : $employees->whereIntegerInRaw('employees.id', $this->reportIds($user));
    }

    public function includes(User $user, Employee $employee): bool
    {
        return $user->can('viewAll', Employee::class) || in_array($employee->id, $this->reportIds($user), true);
    }

    /** @return list<int> Kosong bila akunnya tidak terhubung ke karyawan yang bekerja. */
    private function reportIds(User $user): array
    {
        $ownId = Employee::query()->where('user_id', $user->id)->value('id');

        return $ownId === null ? [] : $this->assignments->allReportIds($ownId, EffectiveDate::today());
    }
}
