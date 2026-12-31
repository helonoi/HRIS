<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\LegalEntities\Pages;

use App\Modules\Organization\Filament\Resources\LegalEntities\LegalEntityResource;
use App\Modules\Organization\Models\LegalEntity;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** @extends EditRecord<LegalEntity> */
final class EditLegalEntity extends EditRecord
{
    protected static string $resource = LegalEntityResource::class;

    /**
     * @param  LegalEntity  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return LegalEntityResource::save($data['name'], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
