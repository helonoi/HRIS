<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\AssignmentReasonRejected;
use App\Modules\Organization\Models\AssignmentReason;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Menghapus alasan buatan HR yang belum pernah dipakai. Internal modul Organization. */
final readonly class DeleteAssignmentReason
{
    /** @throws AssignmentReasonRejected Alasan bawaan, atau alasan yang sudah pernah dipakai. */
    public function handle(AssignmentReason $reason): void
    {
        try {
            DB::transaction(function () use ($reason): void {
                $current = AssignmentReason::query()->lockForUpdate()->findOrFail($reason->id);

                if ($current->code !== null) {
                    throw new AssignmentReasonRejected('Alasan bawaan tidak bisa dihapus.');
                }

                $current->delete();
            });
        } catch (QueryException $exception) {
            // Ditolak foreign key: 23001 dari restrictOnDelete() sejak PostgreSQL 18, 23503 dari yang lain.
            throw in_array($exception->getCode(), ['23001', '23503'], true)
                ? new AssignmentReasonRejected('Alasan ini sudah pernah dipakai, jadi hanya bisa dinonaktifkan.')
                : $exception;
        }
    }
}
