<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Services\MasterData;
use Illuminate\Support\Facades\DB;

/** Menandai departemen dipakai di sebuah badan hukum, atau mengaktifkan lagi penandanya. Internal modul Organization. */
final readonly class MarkDepartment
{
    /** @throws MasterDataRejected Badan hukum atau departemennya nonaktif. */
    public function handle(LegalEntity $legalEntity, Department $department): LegalEntityDepartment
    {
        return DB::transaction(function () use ($legalEntity, $department): LegalEntityDepartment {
            MasterData::requireActive($legalEntity);
            MasterData::requireActive($department);

            $pair = ['legal_entity_id' => $legalEntity->id, 'department_id' => $department->id];
            $mark = (new LegalEntityDepartment)->forceFill($pair);

            // Database yang memutuskan penandanya sudah ada atau belum, karena orang lain bisa menandai bersamaan.
            if (! $mark->saveOrIgnore(uniqueBy: array_keys($pair))) {
                $mark = LegalEntityDepartment::query()->where($pair)->lockForUpdate()->sole();
                $mark->is_active = true;
                $mark->save();
            }

            return $mark;
        });
    }
}
