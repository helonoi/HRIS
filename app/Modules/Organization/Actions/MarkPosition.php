<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\MasterData;
use Illuminate\Support\Facades\DB;

/** Menandai jabatan dipakai di sebuah badan hukum, atau mengaktifkan lagi penandanya. Internal modul Organization. */
final readonly class MarkPosition
{
    /** @throws MasterDataRejected Badan hukum atau jabatannya nonaktif. */
    public function handle(LegalEntity $legalEntity, Position $position): LegalEntityPosition
    {
        return DB::transaction(function () use ($legalEntity, $position): LegalEntityPosition {
            MasterData::requireActive($legalEntity);
            MasterData::requireActive($position);

            $pair = ['legal_entity_id' => $legalEntity->id, 'position_id' => $position->id];
            $mark = (new LegalEntityPosition)->forceFill($pair);

            // Database yang memutuskan penandanya sudah ada atau belum, karena orang lain bisa menandai bersamaan.
            if (! $mark->saveOrIgnore(uniqueBy: array_keys($pair))) {
                $mark = LegalEntityPosition::query()->where($pair)->lockForUpdate()->sole();
                $mark->is_active = true;
                $mark->save();
            }

            return $mark;
        });
    }
}
