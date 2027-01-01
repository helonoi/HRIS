<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use Filament\Forms\Components\CheckboxList;

/** Isian badan hukum pemakai, yang sama di halaman departemen dan jabatan. */
final class LegalEntityMarks
{
    public static function field(): CheckboxList
    {
        return CheckboxList::make('legal_entity_ids')->label('Dipakai di badan hukum')
            ->helperText('Hanya bisa dipilih untuk karyawan di badan hukum yang dicentang. Karyawan yang sudah memakainya tidak berubah.')
            // Yang nonaktif hanya ditawarkan bila memang sudah tercentang, supaya bisa dilepas.
            ->options(fn (Department|Position|null $record): array => LegalEntity::query()->where('is_active', true)
                ->orWhereIn('id', $record?->legalEntities->modelKeys() ?? [])->orderBy('name')->pluck('name', 'id')->all());
    }
}
