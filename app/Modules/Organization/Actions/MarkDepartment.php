<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Support\Facades\DB;

/** Menandai departemen dipakai di sebuah badan hukum, atau mengaktifkan lagi penandanya. Internal modul Organization. */
final readonly class MarkDepartment
{
    public function handle(LegalEntity $legalEntity, Department $department): LegalEntityDepartment
    {
        return DB::transaction(function () use ($legalEntity, $department): LegalEntityDepartment {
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
