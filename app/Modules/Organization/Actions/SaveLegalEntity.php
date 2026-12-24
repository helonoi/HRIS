<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menambah badan hukum, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveLegalEntity
{
    /** @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai. */
    public function handle(string $name, LegalEntity $legalEntity = new LegalEntity): LegalEntity
    {
        $legalEntity->name = NameCleaner::clean($name);

        try {
            $legalEntity->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'legal_entities_name_unique'
                ? new NameRejected('Nama badan hukum ini sudah dipakai.')
                : $exception;
        }

        return $legalEntity;
    }
}
