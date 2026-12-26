<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\MasterData;
use Illuminate\Support\Facades\DB;

/** Menonaktifkan data induk, atau mengaktifkannya lagi. Yang sudah memakainya tidak berubah. Internal modul Organization. */
final readonly class SwitchMasterData
{
    /**
     * @template TRecord of LegalEntity|Branch|Department|Position|JobGrade
     *
     * @param  TRecord  $record
     * @return TRecord Data yang dibaca ulang. Yang diterima bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws MasterDataRejected Badan hukumnya masih punya cabang aktif, atau cabangnya milik badan hukum nonaktif.
     */
    public function handle(LegalEntity|Branch|Department|Position|JobGrade $record, bool $active): LegalEntity|Branch|Department|Position|JobGrade
    {
        return DB::transaction(function () use ($record, $active): LegalEntity|Branch|Department|Position|JobGrade {
            // Kunci yang sama dengan milik UPDATE: menahan MasterData::requireActive(), tetapi tidak menahan foreign key.
            $current = $record->newQuery()->lock('for no key update')->findOrFail($record->getKey());

            if ($current instanceof Branch && $active) {
                // Cabang dulu, baru badan hukumnya. Yang menonaktifkan badan hukum tidak mengunci cabang, jadi tidak saling menunggu.
                MasterData::requireActive($current->legalEntity()->sole());
            }

            if ($current instanceof LegalEntity && ! $active && Branch::query()->where(['legal_entity_id' => $current->id, 'is_active' => true])->exists()) {
                throw new MasterDataRejected('Badan hukum ini masih punya cabang aktif. Nonaktifkan cabangnya lebih dulu.');
            }

            $current->is_active = $active;
            $current->save();

            return $current;
        });
    }
}
