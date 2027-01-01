<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Contracts\EmploymentPeriod;
use App\Modules\Organization\Contracts\PositionGradeEntry;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Membaca riwayat penempatan. Internal modul Organization; pemanggil memakai EmployeeAssignments. Setiap method hanya
 * memakai satu query, supaya hasilnya tidak tercampur bila ada yang menyimpan perubahan di tengahnya.
 */
final readonly class DatabaseEmployeeAssignments implements EmployeeAssignments
{
    private const array WORKING = [AssignmentStatus::Onboarding, AssignmentStatus::Active];

    public function on(int $employeeId, DateTimeInterface $date): ?AssignmentSnapshot
    {
        return $this->forMany([$employeeId], $date)[$employeeId];
    }

    public function forMany(array $employeeIds, DateTimeInterface $date): array
    {
        $day = EffectiveDate::day($date);

        // Mulai dari karyawannya, supaya yang tidak bekerja pada hari itu berbeda dari yang tidak ada.
        $rows = DB::table('employees')
            ->leftJoinLateral($this->working('employees.id', $day), 'assignment')
            ->leftJoinLateral($this->working('assignment.manager_id', $day), 'manager')
            ->leftJoinLateral($this->grade($day), 'grade')
            ->leftJoin('legal_entities', 'legal_entities.id', 'assignment.legal_entity_id')
            ->leftJoin('branches', 'branches.id', 'assignment.branch_id')
            ->leftJoin('departments', 'departments.id', 'assignment.department_id')
            ->leftJoin('positions', 'positions.id', 'assignment.position_id')
            // Tanpa parameter per id, yang jumlahnya dibatasi PostgreSQL.
            ->whereIntegerInRaw('employees.id', $employeeIds)
            ->select([
                'employees.id as asked_id', 'assignment.*', 'manager.employee_id as working_manager_id',
                'legal_entities.name as legal_entity_name', 'branches.name as branch_name',
                'departments.name as department_name', 'positions.name as position_name',
                'grade.job_grade_id', 'grade.name as grade_name', 'grade.rank as grade_rank', 'grade.effective_from as grade_effective_from',
            ])
            // Perubahan berikutnya mengakhiri penempatan ini, apa pun statusnya.
            ->selectSub(DB::table('employee_assignments')->whereColumn('employee_id', 'employees.id')
                ->whereNull('voided_at')->where('effective_from', '>', $day)->selectRaw('min(effective_from) - 1'), 'effective_through')
            ->get();

        $snapshots = [];

        foreach ($rows as $row) {
            $snapshots[$row->asked_id] = $row->id === null ? null : $this->snapshot($row);
        }

        $missing = array_diff($employeeIds, array_keys($snapshots));

        return $missing === [] ? $snapshots : throw new InvalidArgumentException('Karyawan tidak ada: '.implode(', ', $missing));
    }

    public function directReportIds(int $managerId, DateTimeInterface $date): array
    {
        $day = EffectiveDate::day($date);

        return $this->reportsOf($this->workingManager($managerId, $day), 'employees.id', $day)
            ->orderBy('own.employee_id')->pluck('own.employee_id')->all();
    }

    public function allReportIds(int $managerId, DateTimeInterface $date): array
    {
        $day = EffectiveDate::day($date);
        $manager = $this->workingManager($managerId, $day)->select('employees.id');
        $reports = $this->reportsOf(DB::table('reports'), 'reports.employee_id', $day)->select('own.employee_id');

        // UNION, bukan UNION ALL: orang yang sudah ditemukan tidak ditelusuri lagi, jadi lingkaran pun berhenti.
        $rows = DB::select("with recursive reports (employee_id) as ({$manager->toSql()} union {$reports->toSql()})
            select employee_id from reports where employee_id <> ? order by employee_id",
            [...$manager->getBindings(), ...$reports->getBindings(), $managerId]);

        return array_column($rows, 'employee_id');
    }

    public function approverFor(int $employeeId, DateTimeInterface $date): ?int
    {
        $day = EffectiveDate::day($date);

        // `climb`: atasan langsung, lalu naik selama orangnya tidak bekerja. Jadi yang bekerja paling banyak satu, yaitu `found`.
        $manager = DB::table('employees')->joinLateral($this->working('employees.id', $day), 'own')->where('employees.id', $employeeId)->select('own.manager_id');
        $climb = DB::table('climb')->joinLateral($this->latest('climb.employee_id', $day)->whereIn('status', self::WORKING), 'last')
            ->whereNotExists($this->working('climb.employee_id', $day))->select('last.manager_id');
        $found = DB::table('climb')->whereExists($this->working('climb.employee_id', $day))->select('climb.employee_id');
        // `above`: orang yang ditemukan dan semua atasannya. Karyawan ini ada di sana bila yang ditemukan dirinya atau bawahannya.
        $above = DB::table('above')->joinLateral($this->working('above.employee_id', $day), 'own')->select('own.manager_id');

        // UNION, bukan UNION ALL, supaya data yang melingkar pun berhenti.
        $row = DB::selectOne("with recursive climb (employee_id) as ({$manager->toSql()} union {$climb->toSql()}),
                found as ({$found->toSql()}),
                above (employee_id) as (select employee_id from found union {$above->toSql()})
            select (select employee_id from found where not exists (select from above where above.employee_id = employees.id)) as approver_id
            from employees where id = ?",
            [...$manager->getBindings(), ...$climb->getBindings(), ...$found->getBindings(), ...$above->getBindings(), $employeeId]);

        return $row === null ? throw new InvalidArgumentException("Karyawan tidak ada: {$employeeId}") : $row->approver_id;
    }

    public function needingNewManager(DateTimeInterface $today): array
    {
        $day = EffectiveDate::day($today);
        // Setiap penempatan berlaku sampai penempatan berikutnya, apa pun statusnya, jadi statusnya baru disaring sesudahnya.
        $placements = DB::table('employee_assignments')->whereNull('voided_at')->select(['employee_id', 'manager_id', 'status'])
            ->selectRaw('daterange(effective_from, lead(effective_from) over (partition by employee_id order by effective_from)) as days');
        $working = DB::query()->fromSub($placements, 'placement')->whereIn('status', self::WORKING);

        // Masa kosong digabung dulu per karyawan, supaya perubahan lain di tengahnya tidak menggeser hari pertamanya.
        $rows = DB::select("with working as ({$working->toSql()}),
                present as (select employee_id, range_agg(days) as days from working group by employee_id),
                vacant as (select own.employee_id, unnest(range_agg(datemultirange(own.days) - coalesce(present.days, '{}'))) as days
                    from working as own left join present on present.employee_id = own.manager_id
                    where own.manager_id is not null group by own.employee_id)
            select employee_id, min(lower(days)) as vacant_from from vacant where days && daterange(?, null)
            group by employee_id order by vacant_from, employee_id", [...$working->getBindings(), $day]);

        return array_map(fn (string $from): DateTimeImmutable => new DateTimeImmutable($from, new DateTimeZone('UTC')),
            array_column($rows, 'vacant_from', 'employee_id'));
    }

    public function employmentPeriods(int $employeeId): array
    {
        // Mulai dari karyawannya, supaya yang belum punya penempatan berbeda dari yang tidak ada.
        $rows = DB::table('employees')
            ->leftJoin('employee_assignments as own', fn (JoinClause $join) => $join->on('own.employee_id', 'employees.id')->whereNull('own.voided_at'))
            ->where('employees.id', $employeeId)->orderBy('own.effective_from')->get(['own.status', 'own.effective_from']);

        if ($rows->isEmpty()) {
            throw new InvalidArgumentException("Karyawan tidak ada: {$employeeId}");
        }

        $periods = [];
        $joinedOn = $activeFrom = null;

        foreach ($rows->whereNotNull('status') as $row) {
            $status = AssignmentStatus::from($row->status);
            $day = new DateTimeImmutable($row->effective_from, new DateTimeZone('UTC'));

            if ($status->isWorking()) {
                $joinedOn ??= $day;
                $activeFrom ??= $status === AssignmentStatus::Active ? $day : null;

                continue;
            }

            if ($joinedOn !== null && $status === AssignmentStatus::Exited) {
                $periods[] = new EmploymentPeriod($joinedOn, $activeFrom, $day->modify('-1 day'));
            }

            $joinedOn = $activeFrom = null;
        }

        return $joinedOn === null ? $periods : [...$periods, new EmploymentPeriod($joinedOn, $activeFrom, null)];
    }

    /** Satu baris `employees` bila orang itu bekerja pada hari itu, atau kosong. */
    private function workingManager(int $managerId, string $day): Builder
    {
        return DB::table('employees')->joinLateral($this->working('employees.id', $day), 'manager')->where('employees.id', $managerId);
    }

    /** Menambahkan baris `own`: penempatan bawahan langsung dari orang di $managerColumn yang berlaku pada hari itu. */
    private function reportsOf(Builder $managers, string $managerColumn, string $day): Builder
    {
        return $managers->join('employee_assignments as own', 'own.manager_id', $managerColumn)
            // Sudah dijamin baris di bawahnya. Ditulis supaya index manager_id, yang hanya memuat baris berlaku, terpakai.
            ->whereNull('own.voided_at')
            ->where('own.id', $this->working('own.employee_id', $day)->select('id'));
    }

    /** Baris penempatan yang berlaku pada hari itu untuk karyawan di $employeeColumn. Kosong bila ia tidak bekerja. */
    private function working(string $employeeColumn, string $day): Builder
    {
        // Status diperiksa sesudah baris terakhirnya dipilih. Kalau sebelumnya, orang yang keluar kembali ke penempatan lamanya.
        return DB::query()->fromSub($this->latest($employeeColumn, $day), 'latest')->whereIn('status', self::WORKING);
    }

    /** Baris terakhir sampai hari itu untuk karyawan di $employeeColumn, apa pun statusnya, termasuk keluar. */
    private function latest(string $employeeColumn, string $day): Builder
    {
        return DB::table('employee_assignments')->whereColumn('employee_id', $employeeColumn)
            ->whereNull('voided_at')->where('effective_from', '<=', $day)
            ->orderByDesc('effective_from')->limit(1);
    }

    /** Golongan yang berlaku pada hari itu untuk baris `assignment`. */
    private function grade(string $day): Builder
    {
        return DB::table('position_grades')->join('job_grades', 'job_grades.id', 'position_grades.job_grade_id')
            ->whereRaw('position_grades.position_id = coalesce(assignment.original_position_id, assignment.position_id)')
            ->whereNull('position_grades.voided_at')->where('position_grades.effective_from', '<=', $day)
            ->orderByDesc('position_grades.effective_from')->limit(1)
            ->select(['position_grades.job_grade_id', 'position_grades.effective_from', 'job_grades.name', 'job_grades.rank']);
    }

    private function snapshot(stdClass $row): AssignmentSnapshot
    {
        // UTC, karena di zona lain jam 00:00 bisa tidak ada pada hari jamnya dimajukan.
        $utc = new DateTimeZone('UTC');

        return new AssignmentSnapshot(
            assignmentId: $row->id,
            status: AssignmentStatus::from($row->status),
            legalEntityId: $row->legal_entity_id,
            legalEntityName: $row->legal_entity_name,
            branchId: $row->branch_id,
            branchName: $row->branch_name,
            departmentId: $row->department_id,
            departmentName: $row->department_name,
            positionId: $row->position_id,
            positionName: $row->position_name,
            managerId: $row->working_manager_id,
            grade: $row->job_grade_id === null ? null : new PositionGradeEntry(
                jobGradeId: $row->job_grade_id,
                name: $row->grade_name,
                rank: $row->grade_rank,
                effectiveFrom: new DateTimeImmutable($row->grade_effective_from, $utc),
            ),
            effectiveFrom: new DateTimeImmutable($row->effective_from, $utc),
            effectiveThrough: $row->effective_through === null ? null : new DateTimeImmutable($row->effective_through, $utc),
        );
    }
}
