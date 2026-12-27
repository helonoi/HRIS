<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use App\Modules\Organization\Services\MasterData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Menghapus data induk yang belum pernah dipakai. Yang memutuskan adalah foreign key di database. Internal modul Organization. */
final readonly class DeleteMasterData
{
    /**
     * Departemen dan jabatan dihapus bersama penandanya, dan jabatan juga bersama riwayat golongannya. Badan hukum tidak:
     * cabang dan penandanya menahan penghapusannya.
     *
     * @throws MasterDataRejected Datanya, atau salah satu penandanya, dirujuk data lain. Tidak ada yang terhapus.
     */
    public function handle(LegalEntity|Branch|Department|Position|JobGrade $record): void
    {
        try {
            DB::transaction(function () use ($record): void {
                // Menahan orang yang baru mau memakainya, sehingga tidak ada penanda atau golongan baru di antara perintah di bawah.
                $current = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());

                $owned = match ($current::class) {
                    Department::class => [LegalEntityDepartment::query()->where('department_id', $current->id)],
                    Position::class => [
                        LegalEntityPosition::query()->where('position_id', $current->id),
                        PositionGrade::query()->where('position_id', $current->id),
                    ],
                    default => [],
                };

                // Satu per satu lewat model, karena penghapusan lewat query builder tidak tercatat di audit.
                foreach ($owned as $query) {
                    $query->orderBy('id')->get()->each(fn (LegalEntityDepartment|LegalEntityPosition|PositionGrade $row) => $row->delete());
                }

                $current->delete();
            });
        } catch (QueryException $exception) {
            // Ditolak foreign key: 23001 dari restrictOnDelete() sejak PostgreSQL 18, 23503 dari yang lain.
            throw in_array($exception->getCode(), ['23001', '23503'], true)
                ? new MasterDataRejected(MasterData::label($record).' ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.')
                : $exception;
        }
    }
}
