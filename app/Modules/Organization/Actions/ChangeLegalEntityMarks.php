<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use Illuminate\Support\Facades\DB;

/** Mengganti badan hukum mana saja yang memakai sebuah departemen atau jabatan. Internal modul Organization. */
final readonly class ChangeLegalEntityMarks
{
    public function __construct(
        private MarkDepartment $markDepartment,
        private MarkPosition $markPosition,
        private DeactivateDepartmentMark $deactivateDepartmentMark,
        private DeactivatePositionMark $deactivatePositionMark,
    ) {}

    /**
     * @param  array<int>  $before  Id badan hukum yang tercentang saat pengguna membuka halaman.
     * @param  array<int>  $after  Yang tercentang saat disimpan. Hanya bedanya yang diterapkan, supaya perubahan orang lain
     *                             sejak halaman dibuka tidak tertimpa.
     *
     * @throws MasterDataRejected Badan hukum yang ditambahkan, atau datanya sendiri, nonaktif. Tidak ada yang berubah.
     */
    public function handle(Department|Position $record, array $before, array $after): void
    {
        DB::transaction(function () use ($record, $before, $after): void {
            // Datanya dikunci lebih dulu, supaya yang mengganti penandanya atau menghapusnya bergiliran, bukan saling menunggu.
            $record->newQuery()->lock('for no key update')->findOrFail($record->id);

            foreach (LegalEntity::query()->whereKey(array_diff($after, $before))->orderBy('id')->get() as $legalEntity) {
                $record instanceof Position ? $this->markPosition->handle($legalEntity, $record) : $this->markDepartment->handle($legalEntity, $record);
            }

            $removed = array_diff($before, $after);

            if ($record instanceof Position) {
                LegalEntityPosition::query()->where('position_id', $record->id)->whereIn('legal_entity_id', $removed)
                    ->orderBy('legal_entity_id')->get()->each($this->deactivatePositionMark->handle(...));
            } else {
                LegalEntityDepartment::query()->where('department_id', $record->id)->whereIn('legal_entity_id', $removed)
                    ->orderBy('legal_entity_id')->get()->each($this->deactivateDepartmentMark->handle(...));
            }
        });
    }
}
