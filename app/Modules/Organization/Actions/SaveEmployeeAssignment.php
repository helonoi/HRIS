<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Contracts\PositionGrades;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRangeUnconfirmed;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\AssignmentRules;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\ManagerChain;
use App\Modules\Organization\Services\MasterData;
use App\Modules\Organization\Services\TemporaryAssignments;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Mencatat penempatan karyawan mulai tanggal tertentu, sampai perubahan berikutnya. Tanggalnya boleh sudah lewat atau
 * belum tiba. Alasan di perubahan berikutnya tidak diperiksa ulang. Internal modul Organization.
 */
final readonly class SaveEmployeeAssignment
{
    private const array UNIT = ['legal_entity_id', 'branch_id', 'department_id', 'position_id', 'original_position_id'];

    public function __construct(private EmployeeAssignments $assignments, private PositionGrades $positionGrades) {}

    /**
     * @param  int|null  $seenAssignmentId  Id baris yang berlaku pada $effectiveFrom saat pengguna membuka halaman. Null
     *                                      bila karyawannya belum punya penempatan.
     * @param  DateTimeInterface|null  $confirmedThrough  Hari terakhir berlaku yang sudah dikonfirmasi pengguna. Null
     *                                                    berarti tanpa batas akhir.
     * @param  Employee|ManagerOption  $manager  Atasan yang dipilih harus bekerja pada $effectiveFrom. Yang tidak disentuh
     *                                           disalin tanpa diperiksa, walau orangnya sudah keluar, supaya masih
     *                                           terlihat siapa yang perlu digantikan.
     * @param  EmployeeAssignment|null  $corrected  Hanya untuk CorrectEmployeeAssignment: baris salah yang baru dibatalkan di
     *                                              transaksi yang sama. $seenAssignmentId tidak dipakai, dan atasan yang
     *                                              tidak disentuh disalin dari baris ini.
     * @param  bool  $rejoining  Hanya untuk RejoinEmployee: menyusul tanggal keluar atau batal bergabung. $seenAssignmentId
     *                           tidak dipakai, karena yang diperiksa adalah statusnya.
     * @param  bool  $temporary  Hanya untuk SaveTemporaryAssignment: kembali ke penempatan semula sesudah $confirmedThrough,
     *                           yang wajib diisi.
     * @return AssignmentSnapshot Penempatan yang baru disimpan, beserta rentang tanggalnya.
     *
     * @throws AssignmentRangeUnconfirmed Rentang tanggalnya berbeda dari yang dikonfirmasi. Tidak ada yang tersimpan.
     * @throws AssignmentRejected Datanya sudah usang, tidak ada yang berubah, atau tanggal, status, alasan, atau atasannya tidak sah.
     * @throws MasterDataRejected Unit atau penandanya nonaktif, atau cabangnya milik badan hukum lain.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, atau karyawan yang dipilih sebagai atasan tidak ada.
     */
    public function handle(
        Employee $employee,
        DateTimeInterface $effectiveFrom,
        AssignmentStatus $status,
        LegalEntity $legalEntity,
        Branch $branch,
        Department $department,
        Position $position,
        AssignmentReason $reason,
        User $recorder,
        ?int $seenAssignmentId,
        ?DateTimeInterface $confirmedThrough,
        Employee|ManagerOption $manager = ManagerOption::Unchanged,
        ?EmployeeAssignment $corrected = null,
        bool $rejoining = false,
        bool $temporary = false,
    ): AssignmentSnapshot {
        $day = EffectiveDate::day($effectiveFrom);
        $confirmedDay = $confirmedThrough === null ? null : EffectiveDate::day($confirmedThrough);
        // Null untuk selain penugasan sementara.
        $returnsOn = $temporary ? CarbonImmutable::parse($confirmedDay ?? throw new InvalidArgumentException('Tanggal selesai penugasan sementara wajib diisi.'))->addDay() : null;

        try {
            return DB::transaction(function () use ($employee, $effectiveFrom, $day, $status, $legalEntity, $branch, $department, $position, $reason, $recorder, $seenAssignmentId, $confirmedDay, $manager, $corrected, $rejoining, $returnsOn): AssignmentSnapshot {
                // Harus perintah pertama, supaya semua yang dibaca sesudahnya sudah memuat perubahan orang sebelumnya.
                // Seluruh tabelnya, bukan satu karyawan, karena lingkaran atasan melibatkan banyak orang. Pembaca tidak menunggu.
                DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');

                $rows = EmployeeAssignment::query()->where('employee_id', $employee->id)->whereNull('voided_at');
                $replaced = $rows->clone()->where('effective_from', '<=', $day)->orderByDesc('effective_from')->first();
                $next = $rows->clone()->where('effective_from', '>', $day)->orderBy('effective_from')->first();

                if ($corrected !== null) {
                    // Yang dikoreksi penempatan masuk lagi, dan penggantinya masih menyusul tanggal keluar yang sama.
                    $before = $rows->clone()->where('effective_from', '<', $corrected->effective_from->format('Y-m-d'))->orderByDesc('effective_from')->first();
                    $rejoining = $before?->status->isWorking() === false && $before->id === $replaced?->id;
                }

                self::checkReplaced($replaced, $next, $day, $seenAssignmentId, $corrected, $rejoining);
                $returnsOn === null ? TemporaryAssignments::requireNone($replaced, $next)
                    : TemporaryAssignments::requireAllowed($replaced, $next, CarbonImmutable::parse($day), $returnsOn);

                // Selanjutnya diperiksa seperti penempatan pertama, tanpa membandingkannya dengan masa kerja sebelumnya.
                if ($rejoining) {
                    $replaced = null;
                }

                // Alasannya dibaca ulang dan dikunci, supaya tidak dinonaktifkan orang lain sebelum tersimpan.
                $currentReason = AssignmentReason::query()->sharedLock()->find($reason->id);

                if ($currentReason === null || (! $currentReason->is_active && $corrected === null)) {
                    throw new AssignmentRejected('Alasan ini nonaktif atau sudah dihapus. Pilih alasan lain.');
                }

                // Untuk koreksi, perubahan berikutnya diperiksa AssignmentVoider sesudah penggantinya tersimpan.
                if ($returnsOn === null) {
                    AssignmentRules::checkStatus($status, $currentReason->code, $replaced, $corrected === null ? $next : null);
                }

                MasterData::requireActiveUnit($legalEntity, $branch, $department, $position);

                if ($manager instanceof Employee) {
                    $this->checkManager($manager, $employee, $effectiveFrom);
                }

                $change = (new EmployeeAssignment)->forceFill([
                    'employee_id' => $employee->id, 'effective_from' => $day, 'status' => $status,
                    'legal_entity_id' => $legalEntity->id, 'branch_id' => $branch->id, 'department_id' => $department->id, 'position_id' => $position->id,
                    'manager_id' => match ($manager) {
                        ManagerOption::Unchanged => ($corrected ?? $replaced)?->manager_id, ManagerOption::None => null, default => $manager->id,
                    },
                    'reason_id' => $currentReason->id, 'recorder_id' => $recorder->id, 'corrects_id' => $corrected?->id,
                ]);
                $content = ['effective_from', 'status', 'manager_id', ...self::UNIT];

                if ($corrected !== null && $change->only($content) == $corrected->only($content)) {
                    throw new AssignmentRejected('Tidak ada yang dikoreksi. Isinya sama dengan penempatan yang salah.');
                }

                $placementChanged = $replaced?->status !== $status || $change->only(self::UNIT) !== $replaced->only(self::UNIT);
                $managerChanged = $change->manager_id !== $replaced?->manager_id;

                if (! $placementChanged && ! $managerChanged) {
                    throw new AssignmentRejected('Tidak ada yang berubah dari penempatan sebelumnya.');
                }

                if ($returnsOn !== null) {
                    $change->setAttribute('original_position_id', $replaced?->position_id);
                }

                // Selama penugasan sementara, golongannya mengikuti jabatan asli.
                $oldPositionId = $replaced->original_position_id ?? $replaced->position_id ?? $position->id;
                $grades = $this->positionGrades->gradesFor([$position->id, $oldPositionId], $effectiveFrom);

                if ($grades[$position->id] === null) {
                    throw new AssignmentRejected('Jabatan ini belum punya golongan pada tanggal ini. Pilih tanggal lain, atau lengkapi golongan jabatannya.');
                }

                try {
                    AssignmentRules::checkReason($currentReason->code, ! $placementChanged, $replaced?->legal_entity_id !== $legalEntity->id, $grades[$oldPositionId], $grades[$position->id]);
                } catch (AssignmentRejected $exception) {
                    // Koreksi selalu membawa alasan aslinya, jadi saran memilih alasan lain butuh jalan lain.
                    throw $corrected === null ? $exception
                        : new AssignmentRejected($exception->getMessage().' Bila alasannya yang salah, batalkan perubahan ini, lalu catat ulang.');
                }

                $through = $next?->effective_from->subDay();

                if ($returnsOn === null && $through?->format('Y-m-d') !== $confirmedDay) {
                    throw new AssignmentRangeUnconfirmed($change->effective_from, $through);
                }

                $change->save();

                if ($returnsOn !== null && $replaced !== null) {
                    TemporaryAssignments::saveReturn($replaced, $returnsOn, $recorder->id);
                }

                ManagerChain::requireNoLoop($employee->id);
                event(new AssignmentChanged($employee->id, min($change->effective_from, $corrected->effective_from ?? $change->effective_from)));

                return $this->assignments->on($employee->id, $effectiveFrom) ?? throw new LogicException('Penempatan yang baru disimpan tidak terbaca.');
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $exception->index === 'employee_assignments_employee_id_effective_from_unique'
                ? new AssignmentRejected('Penempatan karyawan ini sudah diubah pada tanggal yang sama. Koreksi perubahan yang sudah ada.')
                : $exception;
        }
    }

    /** @throws AssignmentRejected */
    private function checkManager(Employee $manager, Employee $employee, DateTimeInterface $effectiveFrom): void
    {
        if ($manager->id === $employee->id) {
            throw new AssignmentRejected('Karyawan tidak bisa menjadi atasannya sendiri. Pilih orang lain.');
        }

        if ($this->assignments->on($manager->id, $effectiveFrom) === null) {
            throw new AssignmentRejected('Atasan yang dipilih tidak bekerja pada tanggal ini. Pilih orang lain, atau tanggal lain.');
        }
    }

    /** @throws AssignmentRejected */
    private static function checkReplaced(?EmployeeAssignment $replaced, ?EmployeeAssignment $next, string $day, ?int $seenAssignmentId, ?EmployeeAssignment $corrected, bool $rejoining): void
    {
        $ended = $replaced?->status->isWorking() === false;

        $message = match (true) {
            // Penempatan pertama yang dikoreksi memang tidak menggantikan apa pun.
            $replaced === null && $next !== null && ($corrected === null || $corrected->effective_from > $next->effective_from) => 'Tanggal ini sebelum penempatan pertama karyawan ini, yang mulai '
                .$next->effective_from->translatedFormat('j F Y').'. Koreksi penempatan pertama itu.',
            $ended && ! $rejoining => 'Karyawan ini sudah keluar atau batal bergabung pada tanggal ini.',
            $rejoining && ! $ended => 'Masuk lagi hanya untuk karyawan yang sudah keluar atau batal bergabung pada tanggal ini.',
            $rejoining && $replaced->effective_from->format('Y-m-d') === $day => 'Ini hari pertama karyawan ini tidak bekerja, jadi paling cepat ia masuk lagi besoknya. Bila ia tidak pernah berhenti, batalkan keluar atau batal bergabungnya.',
            $rejoining && $corrected === null && $next !== null => 'Karyawan ini sudah tercatat masuk lagi mulai '.$next->effective_from->translatedFormat('j F Y').'. Koreksi penempatan itu.',
            $corrected === null && ! $rejoining && $replaced?->id !== $seenAssignmentId => 'Penempatan karyawan ini sudah berubah sejak halaman dibuka. Muat ulang halaman, lalu periksa lagi.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }
    }
}
