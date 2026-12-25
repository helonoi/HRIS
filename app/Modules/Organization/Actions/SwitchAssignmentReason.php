<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\AssignmentReasonRejected;
use App\Modules\Organization\Models\AssignmentReason;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Menonaktifkan alasan perubahan, atau mengaktifkannya lagi. Internal modul Organization. */
final readonly class SwitchAssignmentReason
{
    /**
     * @return AssignmentReason Alasan yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws AssignmentReasonRejected Alasan yang dipakai sistem tidak bisa dinonaktifkan.
     */
    public function handle(AssignmentReason $reason, bool $active): AssignmentReason
    {
        try {
            return DB::transaction(function () use ($reason, $active): AssignmentReason {
                $current = AssignmentReason::query()->lockForUpdate()->findOrFail($reason->id);
                $current->is_active = $active;
                $current->save();

                return $current;
            });
        } catch (QueryException $exception) {
            // Daftar alasan yang dipakai sistem hanya ada di CHECK. Yang diubah hanya is_active, jadi pasti CHECK itu.
            throw $exception->getCode() === '23514'
                ? new AssignmentReasonRejected('Alasan ini dipakai sistem, jadi tidak bisa dinonaktifkan.')
                : $exception;
        }
    }
}
