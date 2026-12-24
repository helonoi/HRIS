<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Models\LegalEntityPosition;
use Illuminate\Support\Facades\DB;

/** Menonaktifkan penanda jabatan di satu badan hukum. Barisnya tetap ada. Internal modul Organization. */
final readonly class DeactivatePositionMark
{
    /** @return LegalEntityPosition Penanda yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah. */
    public function handle(LegalEntityPosition $mark): LegalEntityPosition
    {
        return DB::transaction(function () use ($mark): LegalEntityPosition {
            $current = LegalEntityPosition::query()->lockForUpdate()->findOrFail($mark->id);
            $current->is_active = false;
            $current->save();

            return $current;
        });
    }
}
