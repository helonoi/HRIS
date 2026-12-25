<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menambah alasan perubahan tanpa kode, atau mengganti nama alasan buatan HR bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveAssignmentReason
{
    /** @throws NameRejected Nama ditolak NameCleaner, sudah dipakai, atau milik alasan bawaan. */
    public function handle(string $name, AssignmentReason $reason = new AssignmentReason): AssignmentReason
    {
        if ($reason->code !== null) {
            throw new NameRejected('Nama alasan bawaan tidak bisa diubah.');
        }

        $reason->name = NameCleaner::clean($name);

        try {
            $reason->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'assignment_reasons_name_unique'
                ? new NameRejected('Nama alasan ini sudah dipakai.')
                : $exception;
        }

        return $reason;
    }
}
