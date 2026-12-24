<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Support\Facades\DB;

/** Menonaktifkan penanda departemen di satu badan hukum. Barisnya tetap ada. Internal modul Organization. */
final readonly class DeactivateDepartmentMark
{
    /** @return LegalEntityDepartment Penanda yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah. */
    public function handle(LegalEntityDepartment $mark): LegalEntityDepartment
    {
        return DB::transaction(function () use ($mark): LegalEntityDepartment {
            $current = LegalEntityDepartment::query()->lockForUpdate()->findOrFail($mark->id);
            $current->is_active = false;
            $current->save();

            return $current;
        });
    }
}
