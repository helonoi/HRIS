<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\AccountAccess;
use App\Modules\Organization\Services\AssignmentEnder;
use App\Modules\Organization\Services\EffectiveDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Mencatat karyawan yang keluar. Tanggalnya boleh sudah lewat atau belum tiba, dan diubah dengan membatalkannya lewat
 * VoidEmployeeAssignment lalu mencatat ulang. Alasan keluar tidak disimpan di sini. Internal modul Organization.
 */
final readonly class ExitEmployee
{
    public function __construct(private AccountAccess $access) {}

    /**
     * @param  DateTimeInterface  $lastWorkingDay  Hari terakhir yang masih terhitung bekerja. Statusnya keluar mulai besoknya.
     *
     * @throws AssignmentRejected Tidak bekerja pada hari itu, atau masih ada perubahan sesudahnya.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(Employee $employee, DateTimeInterface $lastWorkingDay, User $recorder): void
    {
        $this->access->track($employee->id, fn () => AssignmentEnder::end($employee, AssignmentStatus::Exited, CarbonImmutable::parse(EffectiveDate::day($lastWorkingDay))->addDay(), $recorder));
    }
}
