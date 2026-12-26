<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menyimpan nama jabatan. Jabatan baru dibuat lewat CreatePosition, bersama golongannya. Internal modul Organization. */
final readonly class SavePosition
{
    /** @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai. */
    public function handle(string $name, Position $position): Position
    {
        $position->name = NameCleaner::clean($name);

        try {
            $position->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'positions_name_unique'
                ? new NameRejected('Nama jabatan ini sudah dipakai.')
                : $exception;
        }

        return $position;
    }
}
