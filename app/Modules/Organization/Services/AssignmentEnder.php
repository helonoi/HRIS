<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Mengakhiri penempatan, untuk keluar dan batal bergabung. Baris lamanya tetap ada. Internal modul Organization. */
final class AssignmentEnder
{
    /**
     * Bawahannya sengaja tidak diperiksa: yang belum punya atasan pengganti tidak menahan siapa pun yang keluar.
     *
     * @param  AssignmentStatus  $status  Hanya keluar atau batal bergabung.
     * @param  CarbonImmutable  $from  Hari pertama yang tidak lagi terhitung bekerja, berjam 00:00:00.
     *
     * @throws AssignmentRejected Tidak sedang bekerja, sudah aktif padahal batal bergabung, atau masih ada perubahan sesudahnya.
     */
    public static function end(Employee $employee, AssignmentStatus $status, CarbonImmutable $from, User $recorder): void
    {
        DB::transaction(function () use ($employee, $status, $from, $recorder): void {
            // Kunci yang sama dengan SaveEmployeeAssignment, jadi yang dibaca sesudahnya sudah memuat perubahan orang lain.
            DB::statement('LOCK TABLE employee_assignments IN SHARE ROW EXCLUSIVE MODE');
            $rows = EmployeeAssignment::query()->where('employee_id', $employee->id)->whereNull('voided_at')->orderBy('effective_from')->get();
            $last = $rows->last() ?? throw new AssignmentRejected('Karyawan ini belum punya penempatan.');
            $return = null;

            // Ia tidak pernah kembali dari penugasan sementaranya, jadi baris kembalinya ikut batal.
            if ($last->effective_from >= $from && TemporaryAssignments::isReturn($last)) {
                $return = $rows->pop();
                $last = $rows->last();
            }

            $cancelled = $status === AssignmentStatus::DidNotJoin;
            // Mundur sebelum onboarding pertamanya mulai, jadi tidak pernah bekerja satu hari pun.
            $neverStarted = $cancelled && $rows->count() === 1 && $last->status === AssignmentStatus::Onboarding && $last->effective_from >= $from;
            $since = $last->effective_from->translatedFormat('j F Y');

            $message = match (true) {
                $neverStarted => null,
                ! $cancelled && $rows->firstOrFail()->effective_from >= $from => 'Karyawan ini belum mulai bekerja pada tanggal ini. Bila ia mundur, catat sebagai batal bergabung.',
                // Diputuskan pengguna, supaya rencana yang sudah tercatat tidak batal tanpa disadari.
                $last->effective_from >= $from => "Sudah ada perubahan lain mulai {$since}. Batalkan perubahan itu lebih dulu, lalu catat lagi.",
                ! $last->status->isWorking() => "Karyawan ini sudah tidak bekerja sejak {$since}.",
                $cancelled && $last->status !== AssignmentStatus::Onboarding => 'Batal bergabung hanya untuk yang masih onboarding. Karyawan ini sudah aktif, jadi catat sebagai keluar.',
                default => null,
            };

            if ($message !== null) {
                throw new AssignmentRejected($message);
            }

            if ($neverStarted) {
                $last->forceFill(['voided_at' => now()])->save();
            }

            // Waktunya sama persis, supaya TemporaryAssignments::settle() mengenali baris kembali mana yang batal karena ini.
            $now = now();
            $return?->forceFill(['voided_at' => $now])->save();
            $end = (new EmployeeAssignment)->forceFill([
                'employee_id' => $employee->id, 'effective_from' => $from->format('Y-m-d'), 'status' => $status, 'recorder_id' => $recorder->id, 'created_at' => $now,
            ]);
            $end->save();
            event(new AssignmentChanged($employee->id, $end->effective_from));
        });
    }
}
