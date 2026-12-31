<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Branches\Pages;

use App\Modules\Organization\Filament\Resources\Branches\BranchResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListBranches extends ListRecords
{
    protected static string $resource = BranchResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
