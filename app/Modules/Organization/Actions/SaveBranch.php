<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menambah cabang, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveBranch
{
    /** @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai di badan hukum yang sama. */
    public function handle(LegalEntity $legalEntity, string $name, BranchTimeZone $timeZone, Branch $branch = new Branch): Branch
    {
        $branch->name = NameCleaner::clean($name);
        $branch->time_zone = $timeZone;
        $branch->legalEntity()->associate($legalEntity);

        try {
            $branch->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'branches_legal_entity_id_name_unique'
                ? new NameRejected('Nama cabang ini sudah dipakai di badan hukum yang sama.')
                : $exception;
        }

        return $branch;
    }
}
