<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\AssignmentEnder;
use App\Modules\Organization\Services\EffectiveDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** Mencatat orang yang mundur selama onboarding, yang tidak terhitung sebagai karyawan keluar. Internal modul Organization. */
final readonly class CancelEmployeeJoining
{
    /**
     * @param  DateTimeInterface  $effectiveFrom  Hari pertama yang tidak lagi terhitung bekerja. Bila onboarding pertamanya
     *                                            belum mulai pada hari itu, onboarding itu dibatalkan.
     *
     * @throws AssignmentRejected Sudah aktif, sudah keluar, atau masih ada perubahan sesudah tanggal itu.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(Employee $employee, DateTimeInterface $effectiveFrom, User $recorder): void
    {
        AssignmentEnder::end($employee, AssignmentStatus::DidNotJoin, CarbonImmutable::parse(EffectiveDate::day($effectiveFrom)), $recorder);
    }
}
