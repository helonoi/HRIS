<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\EmployeeAssignment;
use Carbon\CarbonImmutable;

/**
 * Menjaga pasangan baris penugasan sementara: penugasannya, dan baris kembali yang menyalin penempatan semula mulai
 * sehari sesudah tanggal selesai. Dipanggil di dalam transaksi yang sudah mengunci `employee_assignments`. Internal
 * modul Organization.
 */
final class TemporaryAssignments
{
    public static function isReturn(EmployeeAssignment $row): bool
    {
        return $row->reason_id === self::returnReasonId();
    }

    /**
     * Untuk perubahan biasa dan koreksi, yang ditolak di tengah penugasan dan tepat sebelumnya.
     *
     * @param  EmployeeAssignment|null  $replaced  Baris yang digantikan.
     * @param  EmployeeAssignment|null  $next  Perubahan berikutnya. Null di tengah penugasan berarti penugasannya tidak
     *                                         punya tanggal selesai, jadi perubahan inilah yang mengakhirinya.
     *
     * @throws AssignmentRejected
     */
    public static function requireNone(?EmployeeAssignment $replaced, ?EmployeeAssignment $next): void
    {
        if ($next !== null && $replaced?->isTemporary() === true) {
            throw new AssignmentRejected('Karyawan ini bertugas sementara mulai '.self::label($replaced->effective_from).' sampai '.self::label($next->effective_from->subDay())
                .'. Percepat tanggal selesainya atau batalkan penugasan itu lebih dulu, lalu catat lagi.');
        }

        // Baris kembalinya salinan penempatan sebelum penugasan, jadi penempatan itu tidak boleh berubah sendiri.
        if ($next?->isTemporary() === true) {
            throw new AssignmentRejected('Sesudah tanggal ini ada penugasan sementara mulai '.self::label($next->effective_from)
                .', yang nanti kembali ke penempatan sebelumnya. Batalkan penugasan itu lebih dulu, lalu catat lagi.');
        }
    }

    /**
     * Untuk penugasan baru.
     *
     * @param  EmployeeAssignment|null  $original  Penempatan semula, yang digantikan selama penugasan.
     *
     * @throws AssignmentRejected
     */
    public static function requireAllowed(?EmployeeAssignment $original, ?EmployeeAssignment $next, CarbonImmutable $from, CarbonImmutable $returnsOn): void
    {
        $message = match (true) {
            $original?->isTemporary() === true => 'Karyawan ini sudah bertugas sementara pada tanggal ini, dan penugasan tidak bisa bertumpuk. Percepat tanggal selesainya atau batalkan penugasan itu lebih dulu.',
            $original?->status !== AssignmentStatus::Active => 'Penugasan sementara hanya untuk karyawan yang sudah aktif pada tanggal ini.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }

        self::requireRoom($from, $next, $returnsOn);
    }

    /**
     * Penugasannya paling sedikit satu hari, dan baris kembalinya belum didahului perubahan lain.
     *
     * @throws AssignmentRejected
     */
    public static function requireRoom(CarbonImmutable $from, ?EmployeeAssignment $next, CarbonImmutable $returnsOn): void
    {
        if ($returnsOn <= $from) {
            throw new AssignmentRejected('Tanggal selesai penugasan tidak boleh sebelum tanggal mulainya.');
        }

        if ($next !== null && $next->effective_from <= $returnsOn) {
            throw new AssignmentRejected('Sudah ada perubahan lain mulai '.self::label($next->effective_from)
                .', sebelum karyawan ini sempat kembali ke penempatan semula. Pilih tanggal selesai yang lebih awal, atau batalkan perubahan itu lebih dulu.');
        }
    }

    /** @param  EmployeeAssignment  $copied  Penempatan semula, atau baris kembali yang digantikan. */
    public static function saveReturn(EmployeeAssignment $copied, CarbonImmutable $from, int $recorderId): void
    {
        (new EmployeeAssignment)->forceFill([
            ...$copied->only(['employee_id', 'status', 'legal_entity_id', 'branch_id', 'department_id', 'position_id', 'manager_id']),
            'effective_from' => $from->format('Y-m-d'), 'reason_id' => self::returnReasonId(), 'recorder_id' => $recorderId,
        ])->save();
    }

    /**
     * Dipanggil sesudah sebuah baris dibatalkan, sebelum penggantinya tersimpan, supaya pasangannya tidak pernah terpisah.
     *
     * @throws AssignmentRejected Yang dibatalkan baris kembali, atau penempatan yang disalin baris kembali.
     */
    public static function settle(EmployeeAssignment $voided): void
    {
        if (self::isReturn($voided)) {
            throw new AssignmentRejected('Ini akhir sebuah penugasan sementara. Ubah tanggal selesainya, atau batalkan penugasannya.');
        }

        $rows = EmployeeAssignment::query()->where('employee_id', $voided->employee_id)->whereNull('voided_at')->orderBy('effective_from')->get();
        $previous = $rows->last(fn (EmployeeAssignment $row): bool => $row->effective_from < $voided->effective_from);
        $next = $rows->first(fn (EmployeeAssignment $row): bool => $row->effective_from > $voided->effective_from);
        self::requireNone(null, $next);

        if ($voided->isTemporary() && $next !== null && self::isReturn($next)) {
            $next->forceFill(['voided_at' => now()])->save();
        }

        // Karyawannya batal keluar, jadi penugasannya berjalan lagi sampai tanggal selesai semula. Pencatatnya tetap yang
        // menentukan tanggal itu. AssignmentEnder menulis kedua waktunya sama.
        if ($voided->status === AssignmentStatus::Exited && $previous?->isTemporary() === true) {
            $return = EmployeeAssignment::query()->where(['employee_id' => $voided->employee_id, 'reason_id' => self::returnReasonId(), 'voided_at' => $voided->created_at])
                ->orderByDesc('id')->firstOrFail();
            self::saveReturn($return, $return->effective_from, $return->recorder_id);
        }
    }

    private static function returnReasonId(): int
    {
        return AssignmentReason::query()->where('code', AssignmentReasonCode::TemporaryAssignmentEnd)->sole()->id;
    }

    private static function label(CarbonImmutable $date): string
    {
        return $date->translatedFormat('j F Y');
    }
}
