<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\LegalEntities\Pages;

use App\Modules\Organization\Filament\Resources\LegalEntities\LegalEntityResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListLegalEntities extends ListRecords
{
    protected static string $resource = LegalEntityResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
