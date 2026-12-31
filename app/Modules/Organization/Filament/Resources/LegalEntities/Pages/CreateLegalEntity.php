<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\LegalEntities\Pages;

use App\Modules\Organization\Filament\Resources\LegalEntities\LegalEntityResource;
use App\Modules\Organization\Models\LegalEntity;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<LegalEntity> */
final class CreateLegalEntity extends CreateRecord
{
    protected static string $resource = LegalEntityResource::class;

    protected static bool $canCreateAnother = false;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): LegalEntity
    {
        return LegalEntityResource::save($data['name']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
